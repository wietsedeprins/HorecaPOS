<?php

declare(strict_types=1);

namespace App\Modules\Qr;

use App\Core\Database\Database;

/** Sprint 14: databank voor bestellen via QR (codes per tafel, instellingen, QR-bestellingen). */
final class QrRepository
{
    public function __construct(private Database $db)
    {
    }

    /** Tafel bij een QR-code (hash), met vestiging en organisatie. @return array<string, mixed>|null */
    public function tableByTokenHash(string $hash): ?array
    {
        $row = $this->db->query(
            "SELECT t.id AS table_id, t.organization_id, t.location_id, t.name AS table_name, t.qr_enabled, t.is_active AND a.is_active AS table_active,
                    l.name AS location_name, l.qr_ordering_enabled, l.qr_requires_confirmation, l.qr_only_when_open, l.qr_max_amount_cents,
                    o.name AS organization_name, o.receipt_name
               FROM POS_tables t
               JOIN POS_floor_areas a ON a.organization_id = t.organization_id AND a.id = t.floor_area_id
               JOIN POS_locations l ON l.organization_id = t.organization_id AND l.id = t.location_id
               JOIN POS_organizations o ON o.id = t.organization_id
              WHERE t.qr_token_hash = ?",
            [$hash],
        )->fetch();

        return $row === false ? null : $row;
    }

    /** Sprint 15: QR-punt (zonder tafel) bij een code. @return array<string, mixed>|null */
    public function pointByTokenHash(string $hash): ?array
    {
        $row = $this->db->query(
            "SELECT p.id AS point_id, p.organization_id, p.location_id, p.name AS point_name, p.is_active, p.event_id, e.name AS event_name,
                    l.name AS location_name, l.qr_ordering_enabled, l.qr_requires_confirmation, l.qr_only_when_open, l.qr_max_amount_cents,
                    o.name AS organization_name, o.receipt_name
               FROM POS_qr_points p
               JOIN POS_locations l ON l.organization_id = p.organization_id AND l.id = p.location_id
               JOIN POS_organizations o ON o.id = p.organization_id
               LEFT JOIN POS_events e ON e.organization_id = p.organization_id AND e.id = p.event_id
              WHERE p.qr_token_hash = ?",
            [$hash],
        )->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function points(int $org, int $locationId): array
    {
        return $this->db->query(
            'SELECT p.id, p.name, p.is_active, p.event_id, e.name AS event_name, p.qr_token_encrypted
               FROM POS_qr_points p LEFT JOIN POS_events e ON e.organization_id = p.organization_id AND e.id = p.event_id
              WHERE p.organization_id = ? AND p.location_id = ? ORDER BY p.name',
            [$org, $locationId],
        )->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function point(int $org, int $id): ?array
    {
        $r = $this->db->query('SELECT * FROM POS_qr_points WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $r === false ? null : $r;
    }

    public function insertPoint(int $org, int $locationId, string $name, ?int $eventId): int
    {
        $this->db->query('INSERT INTO POS_qr_points (organization_id, location_id, name, event_id) VALUES (?, ?, ?, ?)', [$org, $locationId, $name, $eventId]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updatePoint(int $org, int $id, string $name, ?int $eventId, bool $active): void
    {
        $this->db->query('UPDATE POS_qr_points SET name = ?, event_id = ?, is_active = ? WHERE organization_id = ? AND id = ?', [$name, $eventId, (int) $active, $org, $id]);
    }

    public function setPointToken(int $org, int $id, string $hash, string $encrypted): void
    {
        $this->db->query('UPDATE POS_qr_points SET qr_token_hash = ?, qr_token_encrypted = ? WHERE organization_id = ? AND id = ?', [$hash, $encrypted, $org, $id]);
    }

    /** Evenement van deze organisatie (voor een QR-punt). */
    public function eventExists(int $org, int $eventId): bool
    {
        return $this->db->query('SELECT 1 FROM POS_events WHERE organization_id = ? AND id = ?', [$org, $eventId])->fetchColumn() !== false;
    }

    /** @return list<array{id: int, name: string}> */
    public function events(int $org): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            $this->db->query('SELECT id, name FROM POS_events WHERE organization_id = ? ORDER BY starts_on DESC, id DESC LIMIT 50', [$org])->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public function tables(int $org, int $locationId): array
    {
        return $this->db->query(
            'SELECT t.id, t.name, t.qr_enabled, t.qr_token_encrypted, a.name AS area_name, t.is_active AND a.is_active AS active
               FROM POS_tables t JOIN POS_floor_areas a ON a.organization_id = t.organization_id AND a.id = t.floor_area_id
              WHERE t.organization_id = ? AND t.location_id = ? ORDER BY a.sort_order, a.name, t.sort_order, t.name',
            [$org, $locationId],
        )->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function table(int $org, int $tableId): ?array
    {
        $r = $this->db->query('SELECT id, location_id, name, qr_enabled, qr_token_encrypted FROM POS_tables WHERE organization_id = ? AND id = ?', [$org, $tableId])->fetch();

        return $r === false ? null : $r;
    }

    public function setToken(int $org, int $tableId, string $hash, string $encrypted): void
    {
        $this->db->query('UPDATE POS_tables SET qr_token_hash = ?, qr_token_encrypted = ? WHERE organization_id = ? AND id = ?', [$hash, $encrypted, $org, $tableId]);
    }

    public function setTableEnabled(int $org, int $tableId, bool $on): void
    {
        $this->db->query('UPDATE POS_tables SET qr_enabled = ? WHERE organization_id = ? AND id = ?', [(int) $on, $org, $tableId]);
    }

    /** @return array<string, mixed>|null */
    public function settings(int $org, int $locationId): ?array
    {
        $r = $this->db->query(
            'SELECT qr_ordering_enabled, qr_requires_confirmation, qr_only_when_open, qr_max_amount_cents FROM POS_locations WHERE organization_id = ? AND id = ?',
            [$org, $locationId],
        )->fetch();

        return $r === false ? null : [
            'enabled' => (bool) $r['qr_ordering_enabled'],
            'requires_confirmation' => (bool) $r['qr_requires_confirmation'],
            'only_when_open' => (bool) $r['qr_only_when_open'],
            'max_amount_cents' => (int) $r['qr_max_amount_cents'],
        ];
    }

    /** @param array{enabled: bool, requires_confirmation: bool, only_when_open: bool, max_amount_cents: int} $s */
    public function saveSettings(int $org, int $locationId, array $s): void
    {
        $this->db->query(
            'UPDATE POS_locations SET qr_ordering_enabled = ?, qr_requires_confirmation = ?, qr_only_when_open = ?, qr_max_amount_cents = ? WHERE organization_id = ? AND id = ?',
            [(int) $s['enabled'], (int) $s['requires_confirmation'], (int) $s['only_when_open'], $s['max_amount_cents'], $org, $locationId],
        );
    }

    public function hasOpenCashSession(int $org, int $locationId): bool
    {
        return $this->db->query("SELECT 1 FROM POS_cash_sessions WHERE organization_id = ? AND location_id = ? AND status = 'open' LIMIT 1", [$org, $locationId])->fetchColumn() !== false;
    }

    // ---------------------------------------------------------------- QR-bestellingen

    /** @param list<array<string, mixed>> $lines */
    public function insertGuestOrder(array $g, array $lines): int
    {
        $this->db->query(
            'INSERT INTO POS_guest_orders (public_id, organization_id, location_id, table_id, point_id, guest_name, status, note, total_cents, ip_prefix, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$g['public_id'], $g['organization_id'], $g['location_id'], $g['table_id'] ?? null, $g['point_id'] ?? null, $g['guest_name'] ?? null, 'pending', $g['note'], $g['total_cents'], $g['ip_prefix'], $g['created_at']],
        );
        $id = (int) $this->db->pdo()->lastInsertId();
        foreach ($lines as $l) {
            $this->db->query(
                'INSERT INTO POS_guest_order_lines (organization_id, guest_order_id, variant_id, product_name, variant_name, quantity, unit_price_cents, note) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$g['organization_id'], $id, $l['variant_id'], $l['product_name'], $l['variant_name'], $l['quantity'], $l['unit_price_cents'], $l['note']],
            );
        }

        return $id;
    }

    /** @return array<string, mixed>|null */
    public function guestOrder(int $org, int $id, bool $forUpdate = false): ?array
    {
        $r = $this->db->query('SELECT * FROM POS_guest_orders WHERE organization_id = ? AND id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$org, $id])->fetch();

        return $r === false ? null : $r;
    }

    /** @return array<string, mixed>|null */
    public function guestOrderByPublicId(int $org, string $kind, int $targetId, string $publicId): ?array
    {
        $col = $kind === 'point' ? 'point_id' : 'table_id';
        $r = $this->db->query("SELECT g.*, o.order_number FROM POS_guest_orders g LEFT JOIN POS_orders o ON o.organization_id = g.organization_id AND o.id = g.order_id
            WHERE g.organization_id = ? AND g.$col = ? AND g.public_id = ?", [$org, $targetId, $publicId])->fetch();

        return $r === false ? null : $r;
    }

    /** @return list<array<string, mixed>> */
    public function lines(int $org, int $guestOrderId): array
    {
        return $this->db->query(
            'SELECT variant_id, product_name, variant_name, quantity, unit_price_cents, note FROM POS_guest_order_lines WHERE organization_id = ? AND guest_order_id = ? ORDER BY id',
            [$org, $guestOrderId],
        )->fetchAll();
    }

    /** Openstaande QR-bestellingen (en die van het laatste kwartier) voor de kassa. @return list<array<string, mixed>> */
    public function forPos(int $org, int $locationId, string $recentSince): array
    {
        return $this->db->query(
            "SELECT g.*, t.name AS table_name, p.name AS point_name, u.display_name AS handled_by
               FROM POS_guest_orders g
               LEFT JOIN POS_tables t ON t.organization_id = g.organization_id AND t.id = g.table_id
               LEFT JOIN POS_qr_points p ON p.organization_id = g.organization_id AND p.id = g.point_id
               LEFT JOIN POS_users u ON u.organization_id = g.organization_id AND u.id = g.handled_by_user_id
              WHERE g.organization_id = ? AND g.location_id = ? AND (g.status = 'pending' OR g.handled_at >= ?)
              ORDER BY g.status = 'pending' DESC, g.created_at",
            [$org, $locationId, $recentSince],
        )->fetchAll();
    }

    public function countPending(int $org, int $locationId): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM POS_guest_orders WHERE organization_id = ? AND location_id = ? AND status = 'pending'", [$org, $locationId])->fetchColumn();
    }

    /** Niet bevestigd binnen de termijn: vervallen. */
    public function expire(int $org, int $locationId, string $before, string $now): int
    {
        return $this->db->query(
            "UPDATE POS_guest_orders SET status = 'expired', handled_at = ? WHERE organization_id = ? AND location_id = ? AND status = 'pending' AND created_at < ?",
            [$now, $org, $locationId, $before],
        )->rowCount();
    }

    public function markHandled(int $org, int $id, string $status, ?string $reason, ?int $orderId, ?int $batchId, int $userId, int $deviceId, string $now): void
    {
        $this->db->query(
            'UPDATE POS_guest_orders SET status = ?, reject_reason = ?, order_id = ?, batch_id = ?, handled_by_user_id = ?, handled_by_device_id = ?, handled_at = ? WHERE organization_id = ? AND id = ?',
            [$status, $reason, $orderId, $batchId, $userId, $deviceId, $now, $org, $id],
        );
    }

    /** Status van de bonnen van een aanvaarde QR-bestelling: true als alles klaar of opgediend is. */
    public function batchReady(int $org, int $batchId): bool
    {
        $r = $this->db->query(
            "SELECT COUNT(*) AS n, SUM(status IN ('ready', 'served')) AS done FROM POS_order_sends WHERE organization_id = ? AND batch_id = ?",
            [$org, $batchId],
        )->fetch();

        return (int) $r['n'] > 0 && (int) $r['done'] === (int) $r['n'];
    }

    /** Wat er aan deze tafel openstaat (alle open rekeningen), voor de gast. @return list<array<string, mixed>> */
    public function tableBill(int $org, int $tableId): array
    {
        return $this->db->query(
            "SELECT l.product_name, l.variant_name, SUM(l.quantity) AS quantity, SUM((l.unit_price_cents + l.modifiers_price_cents) * l.quantity) AS total_cents
               FROM POS_order_lines l JOIN POS_orders o ON o.organization_id = l.organization_id AND o.id = l.order_id
              WHERE o.organization_id = ? AND o.table_id = ? AND o.status = 'open' AND l.voided_at IS NULL
              GROUP BY l.product_name, l.variant_name ORDER BY MIN(l.id)",
            [$org, $tableId],
        )->fetchAll();
    }
}
