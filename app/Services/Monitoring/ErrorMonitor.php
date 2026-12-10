<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Config;
use App\Core\Database\Database;
use App\Services\Backup\BackupService;
use App\Services\Mail\MailQueue;
use PDO;
use Throwable;

/**
 * Sprint 20 (B): bewaking.
 *
 * - Onverwachte fouten (HTTP 500) en mislukte taken worden geteld per plaats in de code en per
 *   route. Bewust zonder foutboodschap: die kan invoer, SQL of persoonsgegevens bevatten. De
 *   volledige (gemaskeerde) melding staat in het logbestand onder de referentiecode.
 * - Taak monitor.digest (elk uur): één e-mail aan platformbeheer (en MONITOR_EMAIL) als er nieuwe
 *   of terugkerende fouten zijn, of als de back-up mislukte of te oud is (die laatste hoogstens één
 *   keer per dag).
 */
class ErrorMonitor
{
    /** Een back-up ouder dan dit is een probleem. */
    public const BACKUP_MAX_AGE_HOURS = 48;
    private const BACKUP_ALERT_MARKER = 'monitor.backup_alert';

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
        private MailQueue $mail,
        private Config $config,
        private BackupService $backups,
    ) {
    }

    /** Registreer een fout. Gooit nooit (bewaking mag de foutafhandeling niet breken). */
    public function record(Throwable $e, string $kind, ?string $method, ?string $route, ?string $reference): void
    {
        try {
            $class = substr($e::class, 0, 150);
            $location = substr($this->location($e), 0, 190);
            $route = $route === null ? null : substr($kind === 'task' ? $route : self::normalizeRoute($route), 0, 190);
            $method = $method === null ? null : substr(strtoupper($method), 0, 8);
            $fingerprint = sha1($kind . '|' . $class . '|' . $location . '|' . $method . '|' . $route);
            $now = SystemClock::toDb($this->clock->now());
            $this->db->query(
                'INSERT INTO POS_error_events (fingerprint, kind, exception_class, location, method, route, occurrences, last_reference, first_seen_at, last_seen_at)
                 VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE occurrences = occurrences + 1, last_reference = VALUES(last_reference), last_seen_at = VALUES(last_seen_at)',
                [$fingerprint, $kind, $class, $location, $method, $route, $reference, $now, $now],
            );
        } catch (Throwable) {
            // Databank onbereikbaar of tabel nog niet aangemaakt: het logbestand heeft de fout al.
        }
    }

    /** Getallen en lange codes (QR-codes, tokens) uit een pad halen: geen geheimen of id's in de bewaking. */
    public static function normalizeRoute(string $path): string
    {
        $path = (string) strtok($path, '?');
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            $parts[] = match (true) {
                $seg === '' => '',
                ctype_digit($seg) => '{n}',
                strlen($seg) >= 16 || preg_match('/\d/', $seg) === 1 && strlen($seg) >= 8 => '{code}',
                preg_match('/^[a-z][a-z0-9._-]*$/i', $seg) === 1 => $seg,
                default => '{x}',
            };
        }

        return implode('/', $parts);
    }

    /** @return array<string, mixed> overzicht voor platformbeheer */
    public function overview(): array
    {
        $errors = $this->db->query(
            'SELECT kind, exception_class, location, method, route, occurrences, last_reference, first_seen_at, last_seen_at
             FROM POS_error_events ORDER BY last_seen_at DESC LIMIT 50',
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($errors as &$e) {
            $e['occurrences'] = (int) $e['occurrences'];
        }
        unset($e);
        // Alle bekende taken, ook die nog nooit liepen (verse installatie): last_run_at = null.
        $runs = [];
        foreach ($this->db->query('SELECT task, last_run_at, locked_until FROM POS_task_runs')->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $runs[$t['task']] = $t;
        }
        $tasks = [];
        foreach (\App\Services\Tasks\TaskRunner::TASKS as $task => $interval) {
            $tasks[] = ['task' => $task, 'last_run_at' => $runs[$task]['last_run_at'] ?? null, 'locked_until' => $runs[$task]['locked_until'] ?? null, 'interval_seconds' => $interval];
        }
        $last = $this->backups->lastSuccessful();
        $failed = $this->db->query("SELECT started_at, error_code FROM POS_backups WHERE status = 'failed' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

        return [
            'errors' => $errors,
            'errors_24h' => (int) $this->db->query('SELECT COALESCE(SUM(occurrences), 0) FROM POS_error_events WHERE last_seen_at >= ?', [SystemClock::toDb($this->clock->now()->modify('-1 day'))])->fetchColumn(),
            'tasks' => $tasks,
            'backup' => ['last' => $last, 'last_failed' => $failed === false ? null : $failed, 'problem' => $this->backupProblem()],
            'recipients' => count($this->recipients()),
        ];
    }

    /** Taak: e-mail bij nieuwe of terugkerende fouten, of een back-upprobleem. @return int verstuurde e-mails */
    public function digest(): int
    {
        $new = $this->db->query(
            'SELECT id, kind, exception_class, location, method, route, occurrences, notified_count, last_reference, last_seen_at
             FROM POS_error_events WHERE occurrences > notified_count ORDER BY last_seen_at DESC LIMIT 20',
        )->fetchAll(PDO::FETCH_ASSOC);
        $backup = $this->backupProblem();
        $sendBackup = $backup !== null && $this->backupAlertDue();
        $recipients = $this->recipients();
        if (($new === [] && !$sendBackup) || $recipients === []) {
            return 0; // zonder ontvanger blijft alles "nieuw" tot er iemand is
        }
        $lines = [];
        if ($sendBackup) {
            $lines[] = "BACK-UP: " . $backup . "\n";
        }
        if ($new !== []) {
            $lines[] = "Fouten sinds de vorige melding (zonder foutboodschap; zoek de referentie op in storage/logs):\n";
            foreach ($new as $e) {
                $lines[] = sprintf('- %d× %s in %s%s (laatste %s UTC, referentie %s)', (int) $e['occurrences'] - (int) $e['notified_count'], $e['exception_class'], $e['location'],
                    $e['route'] !== null ? ' bij ' . trim(($e['method'] ?? '') . ' ' . $e['route']) : '', substr((string) $e['last_seen_at'], 0, 16), $e['last_reference'] ?? '—');
            }
        }
        $body = "Hallo,\n\nDe bewaking van HorecaPOS meldt:\n\n" . implode("\n", $lines)
            . "\n\nOverzicht: /platform → Bewaking.\nDit is een automatisch bericht; je krijgt pas een nieuwe e-mail als er iets bijkomt.\n";
        $sent = 0;
        foreach ($recipients as $email) {
            $this->mail->enqueue(null, $email, 'HorecaPOS bewaking: ' . ($sendBackup ? 'back-up' : count($new) . ' fout(en)'), $body);
            $sent++;
        }
        foreach ($new as $e) {
            $this->db->query('UPDATE POS_error_events SET notified_count = ? WHERE id = ?', [(int) $e['occurrences'], (int) $e['id']]);
        }
        if ($sendBackup) {
            $this->db->query('INSERT INTO POS_task_runs (task, last_run_at) VALUES (?, ?) ON DUPLICATE KEY UPDATE last_run_at = VALUES(last_run_at)',
                [self::BACKUP_ALERT_MARKER, SystemClock::toDb($this->clock->now())]);
        }

        return $sent;
    }

    /** Beschrijving van een back-upprobleem, of null als alles in orde is. */
    public function backupProblem(): ?string
    {
        $last = $this->backups->lastSuccessful();
        $failed = $this->db->query("SELECT started_at, error_code FROM POS_backups WHERE status = 'failed' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $limit = SystemClock::toDb($this->clock->now()->modify('-' . self::BACKUP_MAX_AGE_HOURS . ' hours'));
        if ($failed !== false && ($last === null || $failed['started_at'] > $last['started_at'])) {
            return 'de laatste back-up mislukte (' . $failed['error_code'] . ', ' . substr((string) $failed['started_at'], 0, 16) . ' UTC).';
        }
        if ($last === null) {
            // Een nieuwe installatie heeft nog geen back-up: pas na 48 uur een probleem.
            $first = $this->db->query('SELECT MIN(applied_at) FROM POS_schema_migrations')->fetchColumn();

            return is_string($first) && $first < $limit ? 'er is nog geen enkele back-up gelukt.' : null;
        }
        if ($last['started_at'] < $limit) {
            return 'de laatste geslaagde back-up is ouder dan ' . self::BACKUP_MAX_AGE_HOURS . ' uur (' . substr((string) $last['started_at'], 0, 16) . ' UTC).';
        }

        return null;
    }

    private function backupAlertDue(): bool
    {
        $last = $this->db->query('SELECT last_run_at FROM POS_task_runs WHERE task = ?', [self::BACKUP_ALERT_MARKER])->fetchColumn();

        return !is_string($last) || $last < SystemClock::toDb($this->clock->now()->modify('-1 day'));
    }

    /** @return list<string> */
    private function recipients(): array
    {
        $list = $this->db->query("SELECT email FROM POS_platform_users WHERE status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
        $extra = trim((string) $this->config->get('app.monitor_email', ''));
        if ($extra !== '' && filter_var($extra, FILTER_VALIDATE_EMAIL) !== false) {
            $list[] = $extra;
        }

        return array_values(array_unique(array_map('strtolower', array_map('strval', $list))));
    }

    /** Eerste plaats in de eigen code (app/Modules of app/Services), anders waar de fout ontstond. Relatief pad. */
    private function location(Throwable $e): string
    {
        $base = dirname(__DIR__, 3) . '/';
        $frames = array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $e->getTrace());
        foreach ($frames as $f) {
            $file = (string) ($f['file'] ?? '');
            if (str_starts_with($file, $base . 'app/Modules/') || (str_starts_with($file, $base . 'app/Services/') && !str_contains($file, '/Monitoring/'))) {
                return substr($file, strlen($base)) . ':' . (int) ($f['line'] ?? 0);
            }
        }
        $file = $e->getFile();

        return (str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file)) . ':' . $e->getLine();
    }
}
