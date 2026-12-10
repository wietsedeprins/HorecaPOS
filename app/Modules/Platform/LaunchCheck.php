<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Config;
use App\Core\Database\Database;
use App\Modules\Billing\InvoiceService;
use App\Modules\System\LegalText;
use App\Services\Mail\MailQueue;

/**
 * Klaar voor de lancering? (Sprint 11, P5). Alleen controleren en uitleggen: zelf aanmelden en
 * de vindbaarheid zet de uitbater zelf aan in .env. Er wordt niets automatisch ingeschakeld.
 */
final class LaunchCheck
{
    public const TEST_SUBJECT = 'HorecaPOS: testmail van platformbeheer';

    public function __construct(
        private Config $config,
        private Database $db,
        private ClockInterface $clock,
        private InvoiceService $invoices,
        private MailQueue $mail,
        private PlatformAudit $audit,
    ) {
    }

    /** @return array{checks: list<array{key: string, ok: bool, label: string, help: string}>, ready: bool, signup_enabled: bool, site_public: bool} */
    public function run(): array
    {
        $root = dirname(__DIR__, 3);
        $concept = array_values(array_filter(LegalText::DOCUMENTS, static function (string $d) use ($root): bool {
            $f = LegalText::file($root, $d);

            return $f === null || !is_file($f) || str_contains((string) file_get_contents($f), 'CONCEPT') || str_contains((string) file_get_contents($f), '[');
        }));
        $key = (string) $this->config->get('saas.mollie_api_key', '');
        $week = SystemClock::toDb($this->clock->now()->modify('-7 days'));
        $day = SystemClock::toDb($this->clock->now()->modify('-1 day'));
        $from = (string) $this->config->get('mail.from_address', '');
        $driver = (string) $this->config->get('mail.driver', 'mail');
        $mailOk = $this->db->query("SELECT 1 FROM POS_mail_outbox WHERE subject = ? AND status = 'sent' AND sent_at >= ? LIMIT 1", [self::TEST_SUBJECT, $week])->fetchColumn() !== false;
        $tasksOk = $this->db->query("SELECT 1 FROM POS_task_runs WHERE task = 'mail.flush' AND last_run_at >= ?", [$day])->fetchColumn() !== false;
        $backupOk = $this->db->query("SELECT 1 FROM POS_platform_audit WHERE action = 'platform.backup_confirmed' AND occurred_at >= ? LIMIT 1", [SystemClock::toDb($this->clock->now()->modify('-90 days'))])->fetchColumn() !== false;
        // Sprint 20: automatische back-up gelukt in de laatste 48 uur.
        $autoOk = $this->db->query("SELECT 1 FROM POS_backups WHERE status = 'done' AND started_at >= ? LIMIT 1", [SystemClock::toDb($this->clock->now()->modify('-48 hours'))])->fetchColumn() !== false;
        $checks = [
            ['seller', $this->invoices->enabled(), 'Gegevens van de onderneming (facturen)', 'Vul INVOICE_SELLER_… in .env in (naam, adres, ondernemingsnummer) en laat INVOICE_VAT_MODE bevestigen door je boekhouder.'],
            ['legal', $concept === [], 'Juridische teksten nagekeken', $concept === [] ? '' : 'Nog concept of met [in te vullen] velden: ' . implode(', ', $concept) . ' (resources/legal/, zie docs/juridisch/README.md).'],
            ['mollie', str_starts_with($key, 'live_'), 'Mollie live-sleutel', 'MOLLIE_PLATFORM_API_KEY begint met live_ (nu: ' . ($key === '' ? 'leeg' : substr($key, 0, 5) . '…') . ').'],
            ['mail', $mailOk && $driver !== 'log', 'E-mail werkt', $driver === 'log' ? 'MAIL_DRIVER=log: er wordt niets verstuurd. Zet MAIL_DRIVER=mail of smtp in .env.'
                : (filter_var($from, FILTER_VALIDATE_EMAIL) === false ? 'MAIL_FROM_ADDRESS ontbreekt of is ongeldig in .env (bv. noreply@jouwdomein.be).' : 'Stuur een testmail en kijk of hij aankomt (ook in de spam).')],
            ['https', str_starts_with((string) $this->config->get('app.url', ''), 'https://'), 'Beveiligde verbinding (https)', 'APP_URL moet met https:// beginnen.'],
            ['tasks', $tasksOk, 'Periodieke taken liepen de laatste 24 uur', 'Cron voor scripts/cron.php, of gewoon verkeer op de site (taken lopen mee).'],
            ['backup_auto', $autoOk, 'Automatische back-up gelukt (laatste 48 uur)', 'Zie Bewaking hieronder: maak nu een back-up, of kijk waarom hij mislukte.'],
            ['backup', $backupOk, 'Terugzetten van een back-up geoefend (laatste 90 dagen)', 'Download een back-up, zet hem terug in een lege testdatabank (docs/BACKUP.md) en bevestig het hier.'],
        ];
        $checks = array_map(static fn (array $c): array => ['key' => $c[0], 'ok' => (bool) $c[1], 'label' => $c[2], 'help' => $c[1] ? '' : $c[3]], $checks);

        return [
            // Zonder geheimen: alleen de driver en het afzenderadres.
            'mail' => ['driver' => $driver, 'from' => $from, 'smtp_host' => $driver === 'smtp' ? (string) $this->config->get('mail.smtp_host', '') : null],
            'checks' => $checks,
            'ready' => !in_array(false, array_column($checks, 'ok'), true),
            'signup_enabled' => (bool) $this->config->get('saas.signup_enabled', false),
            'site_public' => (bool) $this->config->get('saas.site_public', false),
        ];
    }

    /**
     * Testmail naar het eigen adres; geeft het echte resultaat terug (niet alleen "verstuurd").
     *
     * @param array{id: int, email: string} $user
     * @return array{sent: bool, to: string, error: string|null}
     */
    public function testMail(array $user): array
    {
        $id = $this->mail->enqueue(null, $user['email'], self::TEST_SUBJECT, "Deze testmail bevestigt dat HorecaPOS e-mail kan versturen.\n\nKomt hij in de spam? Kijk de afzender (MAIL_FROM_ADDRESS) en de SPF/DKIM-instellingen van je domein na.\n");
        $row = $this->db->query('SELECT status, last_error FROM POS_mail_outbox WHERE id = ?', [$id])->fetch();
        $sent = ($row['status'] ?? '') === 'sent';
        $error = $sent ? null : (string) ($row['last_error'] ?? 'Onbekende fout.');
        if ((string) $this->config->get('mail.driver', 'mail') === 'log') {
            [$sent, $error] = [false, 'MAIL_DRIVER=log: er wordt niets verstuurd, alleen gelogd. Zet MAIL_DRIVER=mail of smtp in .env.'];
        }
        $this->audit->record($user['id'], null, 'platform.test_mail', ['sent' => $sent]);

        return ['sent' => $sent, 'to' => $user['email'], 'error' => $error];
    }

    public function confirmBackup(int $userId): void
    {
        $this->audit->record($userId, null, 'platform.backup_confirmed');
    }
}
