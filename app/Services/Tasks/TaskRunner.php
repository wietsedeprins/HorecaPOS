<?php

declare(strict_types=1);

namespace App\Services\Tasks;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Logging\Logger;
use App\Modules\Billing\BillingReminders;
use App\Services\Mail\MailQueue;

/**
 * Periodieke taken zonder cron of achtergrondproces (Sprint 10). Ze lopen "opportunistisch" na
 * een gewone aanvraag (zie public/index.php) of via scripts/cron.php als de hosting cron heeft.
 * POS_task_runs houdt per taak bij wanneer ze liep, en een slot voorkomt dat twee aanvragen
 * dezelfde taak tegelijk uitvoeren.
 */
final class TaskRunner
{
    /** taak => minimale tijd tussen twee runs (seconden) */
    public const TASKS = ['mail.flush' => 120, 'billing.reminders' => 3600, 'cleanup' => 86400, 'demo.reset' => 86400, 'hardware' => 3600, 'db.analyze' => 7 * 86400, 'security.digest' => 86400, 'daily.sales' => 3600, 'backup' => 60, 'monitor.digest' => 3600, 'kiosk' => 60];

    /**
     * Sprint 18 (P9): statistieken van de grote tabellen wekelijks bijwerken. MariaDB doet dat zelf
     * pas na veel wijzigingen; met verouderde statistieken koos het een plan dat 1 000 keer trager was.
     */
    public const ANALYZE_TABLES = ['POS_orders', 'POS_order_lines', 'POS_order_sends', 'POS_tickets', 'POS_ticket_lines',
        'POS_ticket_vat', 'POS_ticket_payments', 'POS_fiscal_journal', 'POS_stock_movements', 'POS_audit_log'];
    /** ANALYZE bij voorkeur 's nachts (Brusselse tijd), behalve als het al meer dan 10 dagen geleden is. */
    private const ANALYZE_HOURS = [2, 7];
    private const LOCK_SECONDS = 300;

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
        private MailQueue $mail,
        private BillingReminders $reminders,
        private Logger $logger,
        private \App\Modules\Members\MemberService $members,
        private ?\App\Modules\Qr\DemoService $demo = null,
        private ?\App\Modules\Hardware\RentalService $rentals = null,
        private ?\App\Modules\Hardware\HardwareService $hardware = null,
        private ?\App\Modules\Auth\SecurityDigest $digest = null,
        private ?\App\Modules\Analytics\DailySales $daily = null,
        private ?\App\Services\Backup\BackupService $backup = null,
        private ?\App\Services\Monitoring\ErrorMonitor $monitor = null,
        private ?\App\Modules\Kiosk\KioskService $kiosk = null,
    ) {
    }

    /** Voert de taken uit die aan de beurt zijn. @return array<string, int|string> resultaat per uitgevoerde taak */
    public function runDue(): array
    {
        $done = [];
        // Sprint 18: eerst één SELECT; alleen voor taken die aan de beurt zijn wordt er geschreven.
        $now = $this->clock->now();
        $runs = [];
        foreach ($this->db->query('SELECT task, last_run_at, locked_until FROM POS_task_runs')->fetchAll() as $r) {
            $runs[$r['task']] = $r;
        }
        foreach (self::TASKS as $task => $interval) {
            $run = $runs[$task] ?? null;
            if ($run !== null && !$this->isDue($task, $interval, $run, $now)) {
                continue;
            }
            if (!$this->acquire($task, $interval)) {
                continue;
            }
            try {
                $done[$task] = match ($task) {
                    'mail.flush' => $this->mail->flush(20),
                    'billing.reminders' => $this->reminders->run(),
                    'cleanup' => $this->cleanup(),
                    // Sprint 15: demovereniging van de startpagina elke dag leegmaken.
                    'demo.reset' => $this->demo?->reset() ?? 0,
                    // Sprint 16: verlopen huurreserveringen vrijgeven, herinneren om terug te brengen.
                    'hardware' => $this->rentals?->housekeeping() ?? 0,
                    'db.analyze' => $this->analyze(),
                    // Sprint 19 (D): dagtabel van de omzet bijvullen (de eerste keer: de hele historiek, in stukken).
                    'daily.sales' => $this->daily?->catchUp() ?? 0,
                    // Sprint 20 (A): back-up in stappen (na een Z, 's nachts, of na 30 uur); elke minuut een stuk verder.
                    'backup' => $this->backup?->runDue() ?? 0,
                    // Sprint 20 (B): e-mail bij nieuwe fouten of een back-upprobleem.
                    'monitor.digest' => $this->monitor?->digest() ?? 0,
                    // Sprint 25: betaalde kioskbestellingen afwerken als de kiosk wegviel na het betalen.
                    'kiosk' => $this->kiosk?->housekeeping() ?? 0,
                    // Sprint 18 (B9): blokkades sinds de vorige run (eerste keer: laatste 24 uur).
                    'security.digest' => $this->digest?->run(
                        $run !== null && $run['last_run_at'] !== null ? new \DateTimeImmutable($run['last_run_at'] . ' UTC') : $now->modify('-1 day'),
                        $now,
                    ) ?? 0,
                };
            } catch (\Throwable $e) {
                $this->logger->warning('Taak mislukt', ['task' => $task, 'error' => $e::class]);
                $this->monitor?->record($e, 'task', null, $task, null);
                $done[$task] = 'fout';
            } finally {
                $this->db->query('UPDATE POS_task_runs SET last_run_at = ?, locked_until = NULL WHERE task = ?', [SystemClock::toDb($this->clock->now()), $task]);
            }
        }

        return $done;
    }

    /** @param array{last_run_at: ?string, locked_until: ?string} $run */
    private function isDue(string $task, int $interval, array $run, \DateTimeImmutable $now): bool
    {
        $nowDb = SystemClock::toDb($now);
        if ($run['locked_until'] !== null && $run['locked_until'] >= $nowDb) {
            return false;
        }
        if ($run['last_run_at'] === null) {
            return true;
        }
        if ($run['last_run_at'] > SystemClock::toDb($now->modify("-$interval seconds"))) {
            return false;
        }
        if ($task === 'db.analyze' && $run['last_run_at'] > SystemClock::toDb($now->modify('-10 days'))) {
            $hour = (int) $now->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('G');

            return $hour >= self::ANALYZE_HOURS[0] && $hour < self::ANALYZE_HOURS[1];
        }

        return true;
    }

    /** @return int aantal bijgewerkte tabellen */
    private function analyze(): int
    {
        $n = 0;
        foreach (self::ANALYZE_TABLES as $table) {
            // Vaste lijst hierboven, geen invoer van buiten.
            $this->db->query('ANALYZE TABLE ' . $table)->fetchAll();
            $n++;
        }

        return $n;
    }

    private function acquire(string $task, int $interval): bool
    {
        $now = $this->clock->now();
        $this->db->query('INSERT IGNORE INTO POS_task_runs (task) VALUES (?)', [$task]);
        $stmt = $this->db->query(
            'UPDATE POS_task_runs SET locked_until = ? WHERE task = ? AND (locked_until IS NULL OR locked_until < ?) AND (last_run_at IS NULL OR last_run_at <= ?)',
            [SystemClock::toDb($now->modify('+' . self::LOCK_SECONDS . ' seconds')), $task, SystemClock::toDb($now), SystemClock::toDb($now->modify("-$interval seconds"))],
        );

        return $stmt->rowCount() === 1;
    }

    /** Opruimen: verlopen e-maillinks, oude e-mails in de wachtrij, oude aanmeldpogingen, leden na de bewaartermijn (Sprint 12). @return int rijen */
    private function cleanup(): int
    {
        $now = $this->clock->now();
        $n = $this->db->query('DELETE FROM POS_email_tokens WHERE expires_at < ?', [SystemClock::toDb($now->modify('-1 day'))])->rowCount();
        $n += $this->db->query("DELETE FROM POS_mail_outbox WHERE status IN ('sent', 'failed') AND created_at < ?", [SystemClock::toDb($now->modify('-30 days'))])->rowCount();
        $n += $this->db->query("UPDATE POS_mail_outbox SET body = '' WHERE status = 'failed' AND body <> ''")->rowCount();
        $n += $this->db->query('DELETE FROM POS_auth_throttle WHERE updated_at < ? AND (locked_until IS NULL OR locked_until < ?)', [SystemClock::toDb($now->modify('-7 days')), SystemClock::toDb($now)])->rowCount();
        $n += $this->members->applyRetention();
        // Sprint 16 (privacy): hardware-aanvragen via de website na een jaar wissen.
        $n += $this->hardware?->prune() ?? 0;
        // Sprint 14 (privacy): naam van de rekening en ingekort IP-adres van QR-bestellingen na 30 dagen weg.
        $month = SystemClock::toDb($now->modify('-30 days'));
        $n += $this->db->query("UPDATE POS_orders SET label = NULL WHERE label IS NOT NULL AND status <> 'open' AND closed_at < ?", [$month])->rowCount();
        $n += $this->db->query('UPDATE POS_guest_orders SET ip_prefix = NULL, note = NULL, guest_name = NULL WHERE created_at < ? AND (ip_prefix IS NOT NULL OR note IS NOT NULL OR guest_name IS NOT NULL)', [$month])->rowCount();
        $n += $this->db->query('UPDATE POS_guest_order_lines l JOIN POS_guest_orders g ON g.organization_id = l.organization_id AND g.id = l.guest_order_id
            SET l.note = NULL WHERE g.created_at < ? AND l.note IS NOT NULL', [$month])->rowCount();

        return $n;
    }
}
