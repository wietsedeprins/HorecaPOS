<?php

declare(strict_types=1);

namespace App\Modules\Printing;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;

/** SQL voor printers, routering en de printwachtrij. */
final class PrintRepository
{
    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    public function now(int $plusSeconds = 0): string
    {
        return SystemClock::toDb($this->clock->now()->modify(($plusSeconds >= 0 ? '+' : '') . $plusSeconds . ' seconds'));
    }

    // ---------------------------------------------------------------- printers

    /** @return array<string, mixed>|null */
    public function printer(int $org, int $id): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_printers WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $row === false ? null : self::castPrinter($row);
    }

    /** @return list<array<string, mixed>> */
    public function printers(int $org, int $locationId): array
    {
        return array_map([self::class, 'castPrinter'], $this->db->query('SELECT * FROM POS_printers WHERE organization_id = ? AND location_id = ? ORDER BY name', [$org, $locationId])->fetchAll());
    }

    /** @return list<array<string, mixed>> actieve printers die deze bridge bedient */
    public function printersForBridge(int $org, int $bridgeId): array
    {
        return array_map([self::class, 'castPrinter'], $this->db->query('SELECT * FROM POS_printers WHERE organization_id = ? AND bridge_device_id = ? AND is_active = 1 ORDER BY id', [$org, $bridgeId])->fetchAll());
    }

    /** @param array<string, mixed> $p */
    public function savePrinter(int $org, ?int $id, array $p): int
    {
        $cols = ['location_id', 'name', 'driver', 'transport', 'address', 'bridge_device_id', 'paper_width_mm', 'has_cutter', 'has_drawer', 'fallback_printer_id', 'is_active'];
        $values = array_map(static fn (string $c): mixed => is_bool($p[$c]) ? (int) $p[$c] : $p[$c], $cols);
        if ($id === null) {
            $this->db->query('INSERT INTO POS_printers (organization_id, ' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols)) . ')', array_merge([$org], $values));

            return (int) $this->db->pdo()->lastInsertId();
        }
        $this->db->query('UPDATE POS_printers SET ' . implode(' = ?, ', $cols) . ' = ? WHERE organization_id = ? AND id = ?', array_merge($values, [$org, $id]));

        return $id;
    }

    /** Sprint 16: sleutel voor printen zonder pc (alleen de hash); null = geen sleutel meer. */
    public function setDirectToken(int $org, int $printerId, ?string $hash): void
    {
        $this->db->query('UPDATE POS_printers SET sdp_token_hash = ? WHERE organization_id = ? AND id = ?', [$hash, $org, $printerId]);
    }

    public function markPrinter(int $org, int $printerId, bool $ok, ?string $error): void
    {
        $this->db->query(
            // Sprint 26: ok mét een tekst = waarschuwing (bv. "Papier bijna op"); de printer drukt nog af.
            $ok ? "UPDATE POS_printers SET last_seen_at = ?, last_status = 'ok', last_error = ? WHERE organization_id = ? AND id = ?"
                : "UPDATE POS_printers SET last_status = 'error', last_error = ? WHERE organization_id = ? AND id = ?",
            $ok ? [$this->now(), $error !== null ? mb_substr($error, 0, 200) : null, $org, $printerId] : [mb_substr((string) $error, 0, 200), $org, $printerId],
        );
    }

    // ---------------------------------------------------------------- routering

    /** @return array{printer_id: ?int, mode: string}|null */
    public function areaRoute(int $org, int $areaId): ?array
    {
        $row = $this->db->query('SELECT printer_id, mode FROM POS_print_routes WHERE organization_id = ? AND production_area_id = ?', [$org, $areaId])->fetch();

        return $row === false ? null : ['printer_id' => $row['printer_id'] !== null ? (int) $row['printer_id'] : null, 'mode' => $row['mode']];
    }

    /** @return array{printer_id: ?int, mode: string}|null */
    public function deviceRoute(int $org, int $deviceId): ?array
    {
        $row = $this->db->query('SELECT printer_id, mode FROM POS_print_routes WHERE organization_id = ? AND device_id = ?', [$org, $deviceId])->fetch();

        return $row === false ? null : ['printer_id' => $row['printer_id'] !== null ? (int) $row['printer_id'] : null, 'mode' => $row['mode']];
    }

    public function setRoute(int $org, string $column, int $targetId, ?int $printerId, string $mode): void
    {
        $this->db->query(
            "INSERT INTO POS_print_routes (organization_id, $column, printer_id, mode) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE printer_id = VALUES(printer_id), mode = VALUES(mode)",
            [$org, $targetId, $printerId, $mode],
        );
    }

    /** @return list<array<string, mixed>> */
    public function routes(int $org): array
    {
        return $this->db->query('SELECT production_area_id, device_id, printer_id, mode FROM POS_print_routes WHERE organization_id = ?', [$org])->fetchAll();
    }

    /** @return array<string, mixed>|null toestel (id, type, location_id, status) */
    public function device(int $org, int $deviceId): ?array
    {
        $row = $this->db->query("SELECT id, type, location_id, status FROM POS_devices WHERE organization_id = ? AND id = ?", [$org, $deviceId])->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array{id: int, name: string}> */
    public function areas(int $org): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name']],
            $this->db->query('SELECT id, name FROM POS_production_areas WHERE organization_id = ? ORDER BY sort_order, name', [$org])->fetchAll());
    }

    /** @return list<array{id: int, name: string, type: string}> actieve toestellen van een vestiging */
    public function devices(int $org, int $locationId): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name'], 'type' => $r['type']],
            $this->db->query("SELECT id, name, type FROM POS_devices WHERE organization_id = ? AND location_id = ? AND status <> 'revoked' ORDER BY name", [$org, $locationId])->fetchAll());
    }

    public function areaExists(int $org, int $areaId): bool
    {
        return $this->db->query('SELECT 1 FROM POS_production_areas WHERE organization_id = ? AND id = ?', [$org, $areaId])->fetchColumn() !== false;
    }

    // ---------------------------------------------------------------- jobs

    public function insertJob(int $org, int $locationId, int $printerId, string $type, ?string $sourceType, ?int $sourceId, bool $copy, ?int $userId): int
    {
        $this->db->query(
            'INSERT INTO POS_print_jobs (organization_id, location_id, printer_id, type, source_type, source_id, is_copy, content, created_by_user_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$org, $locationId, $printerId, $type, $sourceType, $sourceId, (int) $copy, '', $userId, $this->now()],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** Inhoud apart zetten (base64): het jobnummer staat zelf op de bon. */
    public function setContent(int $jobId, string $bytes): void
    {
        $this->db->query('UPDATE POS_print_jobs SET content = ? WHERE id = ?', [base64_encode($bytes), $jobId]);
    }

    /** @return array<string, mixed>|null */
    public function job(int $org, int $id, bool $forUpdate = false): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_print_jobs WHERE organization_id = ? AND id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$org, $id])->fetch();

        return $row === false ? null : $row;
    }

    /** Verlopen claims terug in de wachtrij (bridge kreeg geen bevestiging verstuurd). */
    public function releaseExpired(int $org, array $printerIds): void
    {
        if ($printerIds === []) {
            return;
        }
        $this->db->query(
            "UPDATE POS_print_jobs SET status = 'pending', claimed_until = NULL WHERE organization_id = ? AND status = 'claimed' AND claimed_until < ? AND printer_id IN (" . self::in($printerIds) . ')',
            array_merge([$org, $this->now()], $printerIds),
        );
    }

    /**
     * Uitwijken naar de reserveprinter (F8): jobs die langer dan $afterSeconds wachten op een
     * printer met een reserveprinter, en waarvan de printer intussen niet bereikbaar was.
     */
    public function failover(int $org, int $locationId, int $afterSeconds): int
    {
        return $this->db->query(
            "UPDATE POS_print_jobs j JOIN POS_printers p ON p.organization_id = j.organization_id AND p.id = j.printer_id
                JOIN POS_printers f ON f.organization_id = p.organization_id AND f.id = p.fallback_printer_id AND f.is_active = 1
                SET j.original_printer_id = COALESCE(j.original_printer_id, j.printer_id), j.printer_id = f.id
              WHERE j.organization_id = ? AND j.location_id = ? AND j.status = 'pending' AND j.type <> 'drawer' AND j.created_at < ?
                AND (p.last_seen_at IS NULL OR p.last_seen_at < ? OR p.is_active = 0)",
            [$org, $locationId, $this->now(-$afterSeconds), $this->now(-$afterSeconds)],
        )->rowCount();
    }

    /** @param list<int> $printerIds @return list<array<string, mixed>> */
    public function claim(int $org, array $printerIds, int $bridgeId, int $limit, int $leaseSeconds): array
    {
        if ($printerIds === []) {
            return [];
        }
        $rows = $this->db->query(
            "SELECT id FROM POS_print_jobs WHERE organization_id = ? AND status = 'pending' AND (claimed_until IS NULL OR claimed_until <= ?)
                AND printer_id IN (" . self::in($printerIds) . ') ORDER BY id LIMIT ' . max(1, $limit) . ' FOR UPDATE',
            array_merge([$org, $this->now()], $printerIds),
        )->fetchAll(\PDO::FETCH_COLUMN);
        if ($rows === []) {
            return [];
        }
        $ids = array_map('intval', $rows);
        $this->db->query(
            "UPDATE POS_print_jobs SET status = 'claimed', claimed_until = ?, claimed_by = ?, attempts = attempts + 1 WHERE id IN (" . self::in($ids) . ')',
            array_merge([$this->now($leaseSeconds), $bridgeId], $ids),
        );

        return $this->db->query('SELECT id, printer_id, type, is_copy, content, attempts FROM POS_print_jobs WHERE id IN (' . self::in($ids) . ') ORDER BY id', $ids)->fetchAll();
    }

    /** @param int $retryAfter bij 'pending': pas na zoveel seconden opnieuw uitdelen (claimed_until = "niet vóór") */
    public function finish(int $org, int $jobId, string $status, ?string $error, int $retryAfter = 0): void
    {
        $this->db->query(
            'UPDATE POS_print_jobs SET status = ?, printed_at = ?, error = ?, claimed_until = ? WHERE organization_id = ? AND id = ?',
            [$status, $status === 'printed' ? $this->now() : null, $error !== null ? mb_substr($error, 0, 200) : null,
                $status === 'pending' && $retryAfter > 0 ? $this->now($retryAfter) : null, $org, $jobId],
        );
    }

    /** Jobs van een printer opnieuw proberen (mislukt) of annuleren. */
    public function retryFailed(int $org, int $printerId): int
    {
        return $this->db->query("UPDATE POS_print_jobs SET status = 'pending', attempts = 0, error = NULL, claimed_until = NULL WHERE organization_id = ? AND printer_id = ? AND status = 'failed'", [$org, $printerId])->rowCount();
    }

    /** @return list<array<string, mixed>> per printer: wachtende/mislukte jobs en de oudste */
    public function queueSummary(int $org, int $locationId): array
    {
        return $this->db->query(
            "SELECT p.id, p.name, p.last_seen_at, p.last_status, p.last_error, p.is_active,
                    SUM(j.status IN ('pending', 'claimed')) AS waiting, SUM(j.status = 'failed') AS failed,
                    MIN(CASE WHEN j.status IN ('pending', 'claimed') THEN j.created_at END) AS oldest
               FROM POS_printers p LEFT JOIN POS_print_jobs j ON j.organization_id = p.organization_id AND j.printer_id = p.id AND j.status IN ('pending', 'claimed', 'failed')
              WHERE p.organization_id = ? AND p.location_id = ? GROUP BY p.id ORDER BY p.name",
            [$org, $locationId],
        )->fetchAll();
    }

    /** Afgedrukte en geannuleerde jobs ouder dan $days dagen opruimen (F11). */
    public function prune(int $days): int
    {
        return $this->db->query("DELETE FROM POS_print_jobs WHERE status IN ('printed', 'cancelled') AND created_at < ? LIMIT 1000", [$this->now(-$days * 86400)])->rowCount();
    }

    /** @param list<int> $ids */
    private static function in(array $ids): string
    {
        return implode(',', array_fill(0, count($ids), '?'));
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castPrinter(array $r): array
    {
        foreach (['id', 'organization_id', 'location_id', 'bridge_device_id', 'paper_width_mm', 'fallback_printer_id'] as $k) {
            $r[$k] = $r[$k] !== null ? (int) $r[$k] : null;
        }
        foreach (['has_cutter', 'has_drawer', 'is_active'] as $k) {
            $r[$k] = (bool) $r[$k];
        }

        return $r;
    }
}
