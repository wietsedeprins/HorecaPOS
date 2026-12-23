<?php

declare(strict_types=1);

namespace App\Modules\Devices;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;

final class DeviceRepository
{
    public const TYPES = ['pos', 'tablet', 'handheld', 'kds', 'print_bridge', 'kiosk'];

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function find(int $organizationId, int $id): ?array
    {
        $row = $this->db->query(
            'SELECT id, organization_id, location_id, name, type, status, pairing_expires_at, paired_at, last_seen_at, revoked_at, created_at,
                    kiosk_user_id, kiosk_closed, kiosk_max_cents, kiosk_pay, kiosk_language
               FROM POS_devices WHERE organization_id = ? AND id = ?',
            [$organizationId, $id],
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Actief toestel op basis van tokenhash, enkel als vestiging en organisatie actief zijn.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveByTokenHash(string $tokenHash): ?array
    {
        $row = $this->db->query(
            "SELECT d.id, d.organization_id, d.location_id, d.name, d.type, d.last_seen_at, d.offline_pending, d.offline_pending_since,
                    d.kiosk_user_id, d.kiosk_closed, d.kiosk_max_cents, d.kiosk_pay, d.kiosk_language,
                    l.name AS location_name, l.staff_auto_lock_seconds
               FROM POS_devices d
               JOIN POS_locations l ON l.organization_id = d.organization_id AND l.id = d.location_id AND l.status = 'active'
               JOIN POS_organizations o ON o.id = d.organization_id AND o.status = 'active'
              WHERE d.token_hash = ? AND d.status = 'active'",
            [$tokenHash],
        )->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findPendingByPairingHash(string $codeHash): ?array
    {
        $row = $this->db->query(
            "SELECT id, organization_id, location_id, name, type, pairing_expires_at
               FROM POS_devices WHERE pairing_code_hash = ? AND status = 'pending' AND pairing_expires_at > ?",
            [$codeHash, SystemClock::toDb($this->clock->now())],
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param list<int> $locationIds
     * @return list<array<string, mixed>>
     */
    public function listForLocations(int $organizationId, array $locationIds, bool $includeArchived = false): array
    {
        if ($locationIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($locationIds), '?'));
        $rows = $this->db->query(
            "SELECT id, location_id, name, type, status, pairing_expires_at, paired_at, last_seen_at, revoked_at, created_at, archived_at, kiosk_closed, kiosk_max_cents, kiosk_pay, kiosk_language
               FROM POS_devices WHERE organization_id = ? AND location_id IN ($in)" . ($includeArchived ? '' : ' AND archived_at IS NULL') . ' ORDER BY location_id, name, id',
            array_merge([$organizationId], $locationIds),
        )->fetchAll();

        return array_map(static function (array $r): array {
            $r['id'] = (int) $r['id'];
            $r['location_id'] = (int) $r['location_id'];
            $r['kiosk'] = $r['type'] === 'kiosk' ? ['closed' => (bool) $r['kiosk_closed'], 'max_cents' => (int) $r['kiosk_max_cents'], 'pay' => $r['kiosk_pay'], 'language' => $r['kiosk_language']] : null;
            unset($r['kiosk_closed'], $r['kiosk_max_cents'], $r['kiosk_pay'], $r['kiosk_language']);

            return $r;
        }, $rows);
    }

    public function createPending(int $organizationId, int $locationId, string $name, string $type, string $codeHash, int $createdByUserId, int $ttlSeconds): int
    {
        $this->db->query(
            "INSERT INTO POS_devices (organization_id, location_id, name, type, status, pairing_code_hash, pairing_expires_at, paired_by_user_id)
             VALUES (?, ?, ?, ?, 'pending', ?, ?, ?)",
            [$organizationId, $locationId, $name, $type, $codeHash, SystemClock::toDb($this->clock->now()->modify("+$ttlSeconds seconds")), $createdByUserId],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** Nieuwe koppelcode; een ingetrokken toestel wordt opnieuw "pending" (oude token vervalt). */
    public function resetPairing(int $organizationId, int $id, string $codeHash, int $userId, int $ttlSeconds): void
    {
        $this->db->query(
            "UPDATE POS_devices SET status = 'pending', token_hash = NULL, pairing_code_hash = ?, pairing_expires_at = ?,
                    paired_by_user_id = ?, revoked_at = NULL
              WHERE organization_id = ? AND id = ?",
            [$codeHash, SystemClock::toDb($this->clock->now()->modify("+$ttlSeconds seconds")), $userId, $organizationId, $id],
        );
    }

    /** @return bool false als de code intussen al gebruikt werd (race) */
    public function activate(int $id, string $tokenHash): bool
    {
        $now = SystemClock::toDb($this->clock->now());
        $stmt = $this->db->query(
            "UPDATE POS_devices SET status = 'active', token_hash = ?, token_rotated_at = ?, paired_at = ?, last_seen_at = ?,
                    pairing_code_hash = NULL, pairing_expires_at = NULL
              WHERE id = ? AND status = 'pending'",
            [$tokenHash, $now, $now, $now, $id],
        );

        return $stmt->rowCount() === 1;
    }

    public function revoke(int $organizationId, int $id): void
    {
        $this->db->query(
            "UPDATE POS_devices SET status = 'revoked', token_hash = NULL, pairing_code_hash = NULL, pairing_expires_at = NULL, revoked_at = ?
              WHERE organization_id = ? AND id = ?",
            [SystemClock::toDb($this->clock->now()), $organizationId, $id],
        );
    }

    /** last_seen_at hooguit één keer per minuut bijwerken (minder schrijfacties). */
    public function touch(int $id, ?string $lastSeenAt): void
    {
        $now = $this->clock->now();
        if ($lastSeenAt !== null && ($now->getTimestamp() - strtotime($lastSeenAt . ' UTC')) < 60) {
            return;
        }
        $this->db->query('UPDATE POS_devices SET last_seen_at = ? WHERE id = ?', [SystemClock::toDb($now), $id]);
    }

    /**
     * Sprint 21B: hoeveel offline handelingen nog op het toestel wachten (kop X-Offline-Pending).
     * Alleen schrijven als het verandert.
     */
    public function reportPending(int $id, int $pending, ?string $since): void
    {
        $this->db->query('UPDATE POS_devices SET offline_pending = ?, offline_pending_since = ? WHERE id = ?', [$pending, $pending > 0 ? $since : null, $id]);
    }

    /** Sprint 13: echt wissen (nooit gekoppeld); een verwijzing elders laat de database weigeren (23000). */
    public function hardDelete(int $org, int $id): void
    {
        $this->db->transaction(function () use ($org, $id): void {
            $this->db->query('DELETE FROM POS_device_production_areas WHERE organization_id = ? AND device_id = ?', [$org, $id]);
            $this->db->query('DELETE FROM POS_devices WHERE organization_id = ? AND id = ?', [$org, $id]);
        });
    }

    public function setArchived(int $org, int $id, ?string $at): void
    {
        $this->db->query('UPDATE POS_devices SET archived_at = ? WHERE organization_id = ? AND id = ?', [$at, $org, $id]);
    }
}
