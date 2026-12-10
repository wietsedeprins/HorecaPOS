<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use PDO;

/**
 * Sprint 20 (A): automatische back-up van alle POS_-tabellen, zonder cron en zonder mysqldump.
 *
 * - De back-up wordt in kleine stappen gemaakt (hoogstens ± 1 s per stap), zodat hij kan meelopen
 *   met gewone aanvragen op een gedeelde hosting. De voortgang staat in POS_backups.state.
 * - Elke stap voegt een gzip-lid toe aan storage/backups/<naam>.sql.gz. Achter elkaar geplakte
 *   gzip-leden zijn samen een geldig gzip-bestand (gunzip, zlib/gzopen en dus phpMyAdmin lezen ze
 *   in één keer).
 * - Het bestand bevat per tabel DROP TABLE IF EXISTS + CREATE TABLE + INSERT's, met
 *   FOREIGN_KEY_CHECKS=0: terugzetten in phpMyAdmin = één import.
 * - Rijen worden gelezen in volgorde van de primaire sleutel (keyset), nooit met OFFSET.
 * - Een back-up in stappen is geen momentopname: een wijziging tijdens de back-up kan in de ene
 *   tabel wel en in een andere nog niet zitten. Daarom loopt de automatische back-up bij voorkeur
 *   's nachts. Afgesloten dagen (na een Z) veranderen niet meer.
 */
class BackupService
{
    public const PREFIX = 'horecapos-backup-';
    /** Rijen per INSERT-opdracht en per leesbeurt. */
    private const INSERT_ROWS = 200;
    private const READ_ROWS = 1000;
    /** Hoogstens zoveel seconden werk per stap. */
    private const STEP_SECONDS = 1.0;
    /** Een back-up die zo lang niet vooruitging, is mislukt (bv. de server werd herstart). */
    private const STALE_SECONDS = 3600;
    /** Bewaren: de laatste 7 en daarnaast de laatste van elke week, 4 weken. */
    public const KEEP_LATEST = 7;
    public const KEEP_WEEKS = 4;
    /** Automatisch: na een Z-rapport of 's nachts (2–7 u Brussel); na 30 uur zonder back-up op elk uur (zie isDue). */
    private const NIGHT = [2, 7];
    private const DAY_SECONDS = 20 * 3600;
    private const AFTER_Z_SECONDS = 12 * 3600;
    private const LATE_SECONDS = 30 * 3600;
    /** Tabellen waarvan alleen de structuur in de back-up komt. */
    private const STRUCTURE_ONLY = ['POS_backups'];

    private string $directory;

    public function __construct(private Database $db, private ClockInterface $clock, ?string $directory = null)
    {
        $this->directory = $directory ?? dirname(__DIR__, 3) . '/storage/backups';
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /** Voor de taak: een lopende back-up verder zetten, of een nieuwe starten als het tijd is. @return int stappen */
    public function runDue(float $budgetSeconds = 1.5): int
    {
        $running = $this->running();
        if ($running === null) {
            if (!$this->isDue()) {
                return 0;
            }
            $running = $this->start('auto', null);
        }
        $deadline = microtime(true) + $budgetSeconds;
        $steps = 0;
        do {
            $status = $this->step($running);
            $steps++;
        } while ($status === 'running' && microtime(true) < $deadline);

        return $steps;
    }

    /**
     * Tijd voor een automatische back-up?
     * - nog nooit een back-up, of de laatste is ouder dan 30 uur;
     * - na een Z-rapport (sluitingstijd: rustig en de dag is af), als de laatste back-up minstens 12 uur oud is;
     * - 's nachts (2–7 u Brussel), als de laatste minstens 20 uur oud is.
     */
    public function isDue(): bool
    {
        // Net mislukt: niet elke minuut opnieuw proberen (de bewaking meldt het), wel na een uur.
        $failed = $this->db->query("SELECT MAX(started_at) FROM POS_backups WHERE status = 'failed'")->fetchColumn();
        if (is_string($failed) && $failed > SystemClock::toDb($this->clock->now()->modify('-1 hour'))) {
            return false;
        }
        $last = $this->db->query("SELECT MAX(started_at) FROM POS_backups WHERE status = 'done'")->fetchColumn();
        if ($last === null || $last === false) {
            return true;
        }
        $age = $this->clock->now()->getTimestamp() - (new \DateTimeImmutable($last . ' UTC'))->getTimestamp();
        if ($age >= self::LATE_SECONDS) {
            return true;
        }
        if ($age >= self::AFTER_Z_SECONDS && $this->db->query('SELECT 1 FROM POS_z_reports WHERE created_at > ? LIMIT 1', [$last])->fetchColumn() !== false) {
            return true;
        }
        $hour = (int) $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('G');

        return $age >= self::DAY_SECONDS && $hour >= self::NIGHT[0] && $hour < self::NIGHT[1];
    }

    /** Lopende back-up (een vastgelopen exemplaar wordt eerst als mislukt gemarkeerd). */
    public function running(): ?int
    {
        $row = $this->db->query("SELECT id, updated_at FROM POS_backups WHERE status = 'running' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $stale = SystemClock::toDb($this->clock->now()->modify('-' . self::STALE_SECONDS . ' seconds'));
        if ($row['updated_at'] < $stale) {
            $this->fail((int) $row['id'], 'vastgelopen');

            return null;
        }

        return (int) $row['id'];
    }

    /** Start een nieuwe back-up (of geeft de lopende terug). */
    public function start(string $trigger, ?int $platformUserId): int
    {
        if (!$this->lock(5)) {
            throw new \RuntimeException('Er wordt al een back-up gestart.');
        }
        try {
            return $this->startLocked($trigger, $platformUserId);
        } finally {
            $this->unlock();
        }
    }

    private function startLocked(string $trigger, ?int $platformUserId): int
    {
        $existing = $this->running();
        if ($existing !== null) {
            return $existing;
        }
        $this->ensureDirectory();
        $now = $this->clock->now();
        $tables = $this->db->query(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE' AND table_name LIKE 'POS\\_%' ORDER BY table_name",
        )->fetchAll(PDO::FETCH_COLUMN);
        $name = self::PREFIX . $now->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sql.gz';
        $state = ['tables' => array_values(array_map('strval', $tables)), 'index' => 0, 'after' => null, 'rows' => 0];
        $this->db->query(
            'INSERT INTO POS_backups (status, trigger_type, platform_user_id, file_name, state, table_count, started_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            ['running', $trigger, $platformUserId, $name, json_encode($state), count($tables), SystemClock::toDb($now), SystemClock::toDb($now)],
        );
        $id = (int) $this->db->pdo()->lastInsertId();
        $header = "-- HorecaPOS back-up\n-- Gemaakt: " . $now->format('Y-m-d H:i:s') . " UTC, " . count($tables) . " tabellen.\n"
            . "-- Terugzetten: phpMyAdmin > je database > eerst alle tabellen verwijderen > Importeren (dit bestand).\n"
            . "-- Gemaakt in stappen: geen momentopname tot op de seconde (zie docs/BACKUP.md).\n\n"
            . "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n";
        $this->append($name, $header, false);

        return $id;
    }

    /**
     * Eén stap. Twee stappen tegelijk (de taak en het scherm) zouden hetzelfde stuk twee keer
     * wegschrijven; een databaseslot voorkomt dat: wie het slot niet krijgt, doet niets.
     * @return string status na de stap: running, done of failed
     */
    public function step(int $id): string
    {
        if (!$this->lock(0)) {
            return 'running';
        }
        try {
            return $this->stepLocked($id);
        } finally {
            $this->unlock();
        }
    }

    private function lock(int $timeout): bool
    {
        return (int) $this->db->query("SELECT GET_LOCK(CONCAT('hpos_backup_', MD5(DATABASE())), ?)", [$timeout])->fetchColumn() === 1;
    }

    private function unlock(): void
    {
        $this->db->query("SELECT RELEASE_LOCK(CONCAT('hpos_backup_', MD5(DATABASE())))");
    }

    private function stepLocked(int $id): string
    {
        $row = $this->db->query('SELECT status, file_name, state FROM POS_backups WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
        if ($row === false || $row['status'] !== 'running') {
            return $row === false ? 'failed' : (string) $row['status'];
        }
        $name = (string) $row['file_name'];
        $state = json_decode((string) $row['state'], true);
        if (!is_array($state) || !is_file($this->path($name))) {
            $this->fail($id, 'bestand_ontbreekt');

            return 'failed';
        }
        try {
            $deadline = microtime(true) + self::STEP_SECONDS;
            $out = '';
            while ($state['index'] < count($state['tables']) && microtime(true) < $deadline && strlen($out) < 8_000_000) {
                $table = $state['tables'][$state['index']];
                if ($state['after'] === null) {
                    $out .= $this->structure($table);
                    $state['after'] = in_array($table, self::STRUCTURE_ONLY, true) ? 'klaar' : [];
                }
                if ($state['after'] === 'klaar') {
                    $state['index']++;
                    $state['after'] = null;
                    continue;
                }
                [$sql, $last, $count] = $this->rows($table, $state['after']);
                $out .= $sql;
                $state['rows'] += $count;
                if ($count < self::READ_ROWS) {
                    $state['after'] = 'klaar';
                } else {
                    $state['after'] = $last;
                }
            }
            $finished = $state['index'] >= count($state['tables']);
            if ($finished) {
                $out .= "SET FOREIGN_KEY_CHECKS = 1;\n-- Einde van de back-up (" . $state['rows'] . " rijen).\n";
            }
            if ($out !== '') {
                $this->append($name, $out, true);
            }
            $now = SystemClock::toDb($this->clock->now());
            if ($finished) {
                $file = $this->path($name);
                clearstatcache(true, $file);
                $this->db->query(
                    "UPDATE POS_backups SET status = 'done', state = NULL, row_count = ?, size_bytes = ?, sha256 = ?, updated_at = ?, finished_at = ? WHERE id = ?",
                    [$state['rows'], (int) filesize($file), hash_file('sha256', $file), $now, $now, $id],
                );
                $this->prune();

                return 'done';
            }
            $this->db->query('UPDATE POS_backups SET state = ?, row_count = ?, updated_at = ? WHERE id = ?', [json_encode($state), $state['rows'], $now, $id]);

            return 'running';
        } catch (\Throwable $e) {
            $this->fail($id, 'fout_' . substr((new \ReflectionClass($e))->getShortName(), 0, 30));

            return 'failed';
        }
    }

    /** Voortgang van een back-up (voor het scherm). @return array<string, mixed> */
    public function progress(int $id): array
    {
        $row = $this->db->query('SELECT id, status, state, table_count, row_count, size_bytes, error_code FROM POS_backups WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['id' => $id, 'status' => 'failed'];
        }
        $state = json_decode((string) $row['state'], true);

        return ['id' => (int) $row['id'], 'status' => (string) $row['status'], 'tables_done' => is_array($state) ? (int) $state['index'] : (int) $row['table_count'],
            'table_count' => (int) $row['table_count'], 'row_count' => (int) $row['row_count'], 'size_bytes' => (int) $row['size_bytes'], 'error_code' => $row['error_code']];
    }

    /** @return list<array<string, mixed>> */
    public function list(int $limit = 30): array
    {
        $rows = $this->db->query(
            'SELECT b.id, b.status, b.trigger_type, b.file_name, b.table_count, b.row_count, b.size_bytes, b.sha256, b.error_code, b.started_at, b.finished_at, b.removed_at, u.email AS started_by
             FROM POS_backups b LEFT JOIN POS_platform_users u ON u.id = b.platform_user_id ORDER BY b.id DESC LIMIT ' . max(1, min(200, $limit)),
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['available'] = $r['status'] === 'done' && $r['removed_at'] === null && is_file($this->path((string) $r['file_name']));
            foreach (['id', 'table_count', 'row_count', 'size_bytes'] as $k) {
                $r[$k] = (int) $r[$k];
            }
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function lastSuccessful(): ?array
    {
        $row = $this->db->query("SELECT id, file_name, row_count, size_bytes, started_at, finished_at FROM POS_backups WHERE status = 'done' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Pad van een beschikbare back-up, of null. */
    public function fileFor(int $id): ?string
    {
        $name = $this->db->query("SELECT file_name FROM POS_backups WHERE id = ? AND status = 'done' AND removed_at IS NULL", [$id])->fetchColumn();
        if (!is_string($name) || preg_match('/^' . preg_quote(self::PREFIX, '/') . '[0-9]{8}-[0-9]{6}-[0-9a-f]{6}\.sql\.gz$/', $name) !== 1) {
            return null;
        }
        $path = $this->path($name);

        return is_file($path) ? $path : null;
    }

    /** Bewaartermijn: de laatste KEEP_LATEST, plus de laatste van elk van de laatste KEEP_WEEKS weken. @return int verwijderd */
    public function prune(): int
    {
        $done = $this->db->query("SELECT id, file_name, started_at FROM POS_backups WHERE status = 'done' AND removed_at IS NULL ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
        $keep = [];
        $weeks = [];
        $limit = $this->clock->now()->modify('-' . self::KEEP_WEEKS . ' weeks');
        foreach ($done as $i => $b) {
            $at = new \DateTimeImmutable($b['started_at'] . ' UTC');
            $week = $at->format('o-W');
            // De nieuwste van elke week binnen de termijn blijft; de nieuwste KEEP_LATEST altijd.
            if ($i < self::KEEP_LATEST || ($at >= $limit && !isset($weeks[$week]))) {
                $keep[(int) $b['id']] = true;
            }
            $weeks[$week] = true;
        }
        $removed = 0;
        foreach ($done as $b) {
            if (isset($keep[(int) $b['id']])) {
                continue;
            }
            @unlink($this->path((string) $b['file_name']));
            $this->db->query('UPDATE POS_backups SET removed_at = ? WHERE id = ?', [SystemClock::toDb($this->clock->now()), (int) $b['id']]);
            $removed++;
        }
        // Mislukte back-ups: het halve bestand weg, de rij blijft (historiek).
        foreach ($this->db->query("SELECT id, file_name FROM POS_backups WHERE status = 'failed' AND removed_at IS NULL")->fetchAll(PDO::FETCH_ASSOC) as $b) {
            @unlink($this->path((string) $b['file_name']));
            $this->db->query('UPDATE POS_backups SET removed_at = ? WHERE id = ?', [SystemClock::toDb($this->clock->now()), (int) $b['id']]);
        }

        return $removed;
    }

    private function fail(int $id, string $code): void
    {
        $now = SystemClock::toDb($this->clock->now());
        $this->db->query("UPDATE POS_backups SET status = 'failed', state = NULL, error_code = ?, updated_at = ?, finished_at = ? WHERE id = ? AND status = 'running'", [$code, $now, $now, $id]);
        $this->prune();
    }

    private function structure(string $table): string
    {
        $create = $this->db->query('SHOW CREATE TABLE ' . $this->ident($table))->fetch(PDO::FETCH_NUM);

        return "\n-- Tabel " . $table . "\nDROP TABLE IF EXISTS " . $this->ident($table) . ";\n"
            . (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $create[1]) . ";\n";
    }

    /**
     * Volgende rijen van een tabel na sleutel $after.
     *
     * @param list<string|int|null> $after
     * @return array{0: string, 1: list<string|int|null>, 2: int}
     */
    private function rows(string $table, array $after): array
    {
        [$columns, $binary, $pk] = $this->meta($table);
        $order = implode(', ', array_map(fn (string $c): string => $this->ident($c), $pk));
        $where = '';
        if ($after !== []) {
            $where = ' WHERE (' . $order . ') > (' . implode(', ', array_fill(0, count($pk), '?')) . ')';
        }
        $select = implode(', ', array_map(fn (string $c): string => isset($binary[$c]) ? 'HEX(' . $this->ident($c) . ') AS ' . $this->ident($c) : $this->ident($c), $columns));
        $rows = $this->db->query('SELECT ' . $select . ' FROM ' . $this->ident($table) . $where . ' ORDER BY ' . $order . ' LIMIT ' . self::READ_ROWS, $after)->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return ['', $after, 0];
        }
        $pdo = $this->db->pdo();
        $head = 'INSERT INTO ' . $this->ident($table) . ' (' . implode(', ', array_map(fn (string $c): string => $this->ident($c), $columns)) . ") VALUES\n";
        $sql = '';
        foreach (array_chunk($rows, self::INSERT_ROWS) as $chunk) {
            $values = [];
            foreach ($chunk as $r) {
                $v = [];
                foreach ($columns as $c) {
                    $value = $r[$c];
                    $v[] = match (true) {
                        $value === null => 'NULL',
                        isset($binary[$c]) => $value === '' ? "''" : '0x' . $value,
                        default => $pdo->quote((string) $value),
                    };
                }
                $values[] = '(' . implode(', ', $v) . ')';
            }
            $sql .= $head . implode(",\n", $values) . ";\n";
        }
        $last = $rows[count($rows) - 1];
        // Sleutels zijn nooit binair in dit schema; voor de zekerheid toch de ruwe waarde ophalen.
        $key = [];
        foreach ($pk as $c) {
            $key[] = $last[$c];
        }

        return [$sql, $key, count($rows)];
    }

    /** @return array{0: list<string>, 1: array<string, true>, 2: list<string>} kolommen (zonder berekende), binaire kolommen, primaire sleutel */
    private function meta(string $table): array
    {
        $cols = $this->db->query(
            "SELECT column_name, data_type, extra, column_key FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? ORDER BY ordinal_position",
            [$table],
        )->fetchAll(PDO::FETCH_ASSOC);
        $columns = [];
        $binary = [];
        foreach ($cols as $c) {
            $c = array_change_key_case($c, CASE_LOWER);
            if (stripos((string) $c['extra'], 'GENERATED') !== false) {
                continue;
            }
            $columns[] = (string) $c['column_name'];
            if (preg_match('/blob|binary|bit/i', (string) $c['data_type']) === 1) {
                $binary[(string) $c['column_name']] = true;
            }
        }
        $pk = $this->db->query(
            "SELECT column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND table_name = ? AND constraint_name = 'PRIMARY' ORDER BY ordinal_position",
            [$table],
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($pk === []) {
            throw new \RuntimeException('Tabel zonder primaire sleutel');
        }

        return [$columns, $binary, array_values(array_map('strval', $pk))];
    }

    private function ident(string $name): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            throw new \InvalidArgumentException('Ongeldige naam');
        }

        return '`' . $name . '`';
    }

    private function append(string $name, string $sql, bool $append): void
    {
        $gz = gzencode($sql, 6);
        if ($gz === false || file_put_contents($this->path($name), $gz, ($append ? FILE_APPEND : 0) | LOCK_EX) === false) {
            throw new \RuntimeException('Back-upbestand niet schrijfbaar');
        }
    }

    private function path(string $name): string
    {
        return $this->directory . '/' . basename($name);
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Map voor back-ups niet aan te maken');
        }
        // Dubbele beveiliging naast storage/.htaccess: ook deze map nooit via het web.
        $ht = $this->directory . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "Require all denied\n");
        }
    }
}
