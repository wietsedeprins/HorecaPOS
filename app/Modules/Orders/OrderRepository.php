<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Uuid;

/**
 * Alle SQL voor bestellingen, verzendingen, regels en gebeurtenissen.
 * Regels worden nooit bijgewerkt behalve het annuleren (void); nooit verwijderd.
 */
final class OrderRepository
{
    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    private function now(): string
    {
        return SystemClock::toDb($this->clock->now());
    }

    // ---------------------------------------------------------------- bestellingen

    /** @return array<string, mixed>|null */
    public function findOrderByUuid(int $org, string $uuidBin, bool $forUpdate = false): ?array
    {
        $row = $this->db->query(
            'SELECT id, uuid, organization_id, location_id, business_date, order_number, order_type, service_mode, table_id, table_part, covers, status, note, label, opened_at, is_member, member_id
               FROM POS_orders WHERE organization_id = ? AND uuid = ?' . ($forUpdate ? ' FOR UPDATE' : ''),
            [$org, $uuidBin],
        )->fetch();

        return $row === false ? null : $this->castOrder($row);
    }

    /** @return array<string, mixed>|null */
    public function findOrder(int $org, int $id, bool $forUpdate = false): ?array
    {
        $row = $this->db->query(
            'SELECT id, uuid, organization_id, location_id, business_date, order_number, order_type, service_mode, table_id, table_part, covers, status, note, label, opened_at, is_member, member_id
               FROM POS_orders WHERE organization_id = ? AND id = ?' . ($forUpdate ? ' FOR UPDATE' : ''),
            [$org, $id],
        )->fetch();

        return $row === false ? null : $this->castOrder($row);
    }

    /** Volgnummer per vestiging per bedrijfsdag (atomair in de lopende transactie). */
    public function nextOrderNumber(int $locationId, string $businessDate): int
    {
        $this->db->query('INSERT IGNORE INTO POS_order_counters (location_id, business_date, last_number) VALUES (?, ?, 0)', [$locationId, $businessDate]);
        $this->db->query('UPDATE POS_order_counters SET last_number = LAST_INSERT_ID(last_number + 1) WHERE location_id = ? AND business_date = ?', [$locationId, $businessDate]);

        return (int) $this->db->pdo()->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    }

    /** @param array<string, mixed> $o */
    public function insertOrder(array $o): int
    {
        $this->db->query(
            'INSERT INTO POS_orders (uuid, organization_id, location_id, business_date, order_number, order_type, service_mode, table_id, table_part, covers, note, label, opened_by_user_id, opened_by_device_id, opened_at, is_member, member_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$o['uuid'], $o['organization_id'], $o['location_id'], $o['business_date'], $o['order_number'], $o['order_type'], $o['service_mode'],
                $o['table_id'], $o['table_part'] ?? 'A', $o['covers'], $o['note'], $o['label'] ?? null, $o['user_id'], $o['device_id'], $this->now(), (int) ($o['is_member'] ?? false), $o['member_id'] ?? null],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function moveOrder(int $org, int $orderId, int $tableId, string $part = 'A'): void
    {
        $this->db->query('UPDATE POS_orders SET table_id = ?, table_part = ? WHERE organization_id = ? AND id = ?', [$tableId, $part, $org, $orderId]);
    }

    /**
     * Sprint 14 (S8): open delen van een tafel. @return list<string> bv. ['A', 'B']
     */
    public function openParts(int $org, int $tableId, ?int $exceptOrderId = null): array
    {
        return $this->db->query(
            "SELECT table_part FROM POS_orders WHERE organization_id = ? AND table_id = ? AND status = 'open' AND id <> ? ORDER BY table_part",
            [$org, $tableId, $exceptOrderId ?? 0],
        )->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** Naam van de rekening en aantal gasten. */
    public function setLabel(int $org, int $orderId, ?string $label, ?int $covers): void
    {
        $this->db->query('UPDATE POS_orders SET label = ?, covers = ? WHERE organization_id = ? AND id = ?', [$label, $covers, $org, $orderId]);
    }

    /**
     * Sprint 14 (S8): regels naar een andere bestelling. Een keukenbon waarvan alle regels meegaan,
     * gaat mee; anders krijgt de doelbestelling een kopie van de bon (zelfde status en tijd, geen
     * nieuwe afdruk) met de verplaatste regels.
     *
     * @param list<int> $lineIds
     */
    public function moveLines(int $org, array $lineIds, int $targetId): void
    {
        if ($lineIds === []) {
            return;
        }
        $in = implode(',', array_fill(0, count($lineIds), '?'));
        $bySend = [];
        foreach ($this->db->query("SELECT id, send_id FROM POS_order_lines WHERE organization_id = ? AND id IN ($in)", array_merge([$org], $lineIds))->fetchAll() as $r) {
            $bySend[(int) $r['send_id']][] = (int) $r['id'];
        }
        foreach ($bySend as $sendId => $ids) {
            $total = (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines WHERE organization_id = ? AND send_id = ?', [$org, $sendId])->fetchColumn();
            $idIn = implode(',', array_fill(0, count($ids), '?'));
            if ($total === count($ids)) {
                $seq = $this->nextSendSequence($org, $targetId);
                $this->db->query('UPDATE POS_order_sends SET order_id = ?, sequence = ? WHERE organization_id = ? AND id = ?', [$targetId, $seq, $org, $sendId]);
                $this->db->query("UPDATE POS_order_lines SET order_id = ? WHERE organization_id = ? AND id IN ($idIn)", array_merge([$targetId, $org], $ids));
                continue;
            }
            $this->db->query(
                'INSERT INTO POS_order_sends (organization_id, location_id, order_id, batch_id, production_area_id, sequence, course, status, sent_at, status_changed_at, status_changed_by_user_id)
                 SELECT organization_id, location_id, ?, batch_id, production_area_id, ?, course, status, sent_at, status_changed_at, status_changed_by_user_id
                   FROM POS_order_sends WHERE organization_id = ? AND id = ?',
                [$targetId, $this->nextSendSequence($org, $targetId), $org, $sendId],
            );
            $newSend = (int) $this->db->pdo()->lastInsertId();
            $this->db->query("UPDATE POS_order_lines SET order_id = ?, send_id = ? WHERE organization_id = ? AND id IN ($idIn)", array_merge([$targetId, $newSend, $org], $ids));
        }
    }

    /**
     * Naam van de tafel zoals keuken en bediening hem zien: "5", of "5B" zolang de tafel in delen
     * gesplitst is (meer dan één open rekening).
     */
    public function tableDisplayName(int $org, ?int $tableId, string $part): ?string
    {
        if ($tableId === null) {
            return null;
        }
        $name = $this->db->query('SELECT name FROM POS_tables WHERE organization_id = ? AND id = ?', [$org, $tableId])->fetchColumn();
        if ($name === false) {
            return null;
        }

        return count($this->openParts($org, $tableId)) > 1 ? $name . $part : (string) $name;
    }

    /**
     * Verplaatst alle regels en keukenbonnen van $sourceId naar $targetId en markeert de bron als
     * samengevoegd. Geeft het aantal verplaatste regels terug.
     */
    public function mergeInto(int $org, int $sourceId, int $targetId, ?int $covers): int
    {
        $moved = $this->db->query('UPDATE POS_order_lines SET order_id = ? WHERE organization_id = ? AND order_id = ?', [$targetId, $org, $sourceId])->rowCount();
        $this->db->query('UPDATE POS_order_sends SET order_id = ? WHERE organization_id = ? AND order_id = ?', [$targetId, $org, $sourceId]);
        $this->db->query('UPDATE POS_orders SET covers = ? WHERE organization_id = ? AND id = ?', [$covers, $org, $targetId]);
        $this->db->query(
            "UPDATE POS_orders SET status = 'merged', merged_into_order_id = ?, closed_at = ? WHERE organization_id = ? AND id = ? AND status = 'open'",
            [$targetId, $this->now(), $org, $sourceId],
        );

        return $moved;
    }

    public function setOrderStatus(int $org, int $orderId, string $status): void
    {
        $this->db->query('UPDATE POS_orders SET status = ?, closed_at = ? WHERE organization_id = ? AND id = ?', [$status, $this->now(), $org, $orderId]);
    }

    // ---------------------------------------------------------------- batches en verzendingen

    /** @return array{id: int, organization_id: int, order_id: int}|null */
    public function findBatchByUuid(string $uuidBin): ?array
    {
        $row = $this->db->query('SELECT id, organization_id, order_id FROM POS_order_batches WHERE uuid = ?', [$uuidBin])->fetch();

        return $row === false ? null : ['id' => (int) $row['id'], 'organization_id' => (int) $row['organization_id'], 'order_id' => (int) $row['order_id']];
    }

    public function insertBatch(string $uuidBin, int $org, int $orderId, int $userId, ?int $deviceId): int
    {
        $this->db->query(
            'INSERT INTO POS_order_batches (uuid, organization_id, order_id, sent_by_user_id, sent_by_device_id, sent_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$uuidBin, $org, $orderId, $userId, $deviceId, $this->now()],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function nextSendSequence(int $org, int $orderId): int
    {
        return (int) $this->db->query('SELECT COALESCE(MAX(sequence), 0) + 1 FROM POS_order_sends WHERE organization_id = ? AND order_id = ?', [$org, $orderId])->fetchColumn();
    }

    public function insertSend(int $org, int $locationId, int $orderId, int $batchId, ?int $areaId, int $sequence, ?int $course): int
    {
        $this->db->query(
            'INSERT INTO POS_order_sends (organization_id, location_id, order_id, batch_id, production_area_id, sequence, course, sent_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$org, $locationId, $orderId, $batchId, $areaId, $sequence, $course, $this->now()],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return array<string, mixed>|null */
    public function findSend(int $org, int $sendId): ?array
    {
        $row = $this->db->query(
            'SELECT s.id, s.location_id, s.order_id, s.production_area_id, s.status, o.status AS order_status
               FROM POS_order_sends s JOIN POS_orders o ON o.organization_id = s.organization_id AND o.id = s.order_id
              WHERE s.organization_id = ? AND s.id = ?',
            [$org, $sendId],
        )->fetch();

        return $row === false ? null : $row;
    }

    public function setSendStatus(int $org, int $sendId, string $status, int $userId): void
    {
        $this->db->query(
            'UPDATE POS_order_sends SET status = ?, status_changed_at = ?, status_changed_by_user_id = ? WHERE organization_id = ? AND id = ?',
            [$status, $this->now(), $userId, $org, $sendId],
        );
    }

    // ---------------------------------------------------------------- regels

    /** @param array<string, mixed> $l */
    public function insertLine(int $org, int $orderId, int $sendId, array $l): int
    {
        $this->db->query(
            'INSERT INTO POS_order_lines (uuid, organization_id, order_id, send_id, variant_id, product_name, variant_name, quantity, unit_price_cents, modifiers_price_cents, tax_label, tax_rate_basis_points, note, created_at,
                    price_source, token_count, is_prepaid, is_deposit, menu_id, menu_group, menu_name)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [Uuid::toBinary(isset($l['uuid']) && is_string($l['uuid']) ? $l['uuid'] : Uuid::v7()), $org, $orderId, $sendId, $l['variant_id'], $l['product_name'], $l['variant_name'], $l['quantity'],
                $l['unit_price_cents'], $l['modifiers_price_cents'], $l['tax_label'], $l['tax_rate_basis_points'], $l['note'], $this->now(),
                $l['price_source'] ?? 'normal', $l['token_count'] ?? null, (int) ($l['is_prepaid'] ?? false), (int) ($l['is_deposit'] ?? false),
                // Sprint 26: onderdeel van een menu (zelfde menu_group = hetzelfde verkochte menu).
                $l['menu_id'] ?? null, isset($l['menu_group']) ? Uuid::toBinary($l['menu_group']) : null, $l['menu_name'] ?? null],
        );
        $lineId = (int) $this->db->pdo()->lastInsertId();
        foreach ($l['modifiers'] as $m) {
            $this->db->query(
                'INSERT INTO POS_order_line_modifiers (organization_id, line_id, modifier_id, name, price_delta_cents) VALUES (?, ?, ?, ?, ?)',
                [$org, $lineId, $m['id'], $m['name'], $m['price_delta_cents']],
            );
        }

        return $lineId;
    }

    /** @return array<string, mixed>|null */
    public function findLine(int $org, int $lineId): ?array
    {
        $row = $this->db->query(
            'SELECT l.id, l.order_id, l.send_id, l.product_name, l.variant_name, l.quantity, l.voided_at, l.menu_group, l.menu_name, o.location_id, o.status AS order_status
               FROM POS_order_lines l JOIN POS_orders o ON o.organization_id = l.organization_id AND o.id = l.order_id
              WHERE l.organization_id = ? AND l.id = ?',
            [$org, $lineId],
        )->fetch();

        return $row === false ? null : $row;
    }

    public function voidLine(int $org, int $lineId, int $userId, int $approverId, string $reason): bool
    {
        return $this->db->query(
            'UPDATE POS_order_lines SET voided_at = ?, voided_by_user_id = ?, void_approved_by_user_id = ?, void_reason = ?
              WHERE organization_id = ? AND id = ? AND voided_at IS NULL',
            [$this->now(), $userId, $approverId, $reason, $org, $lineId],
        )->rowCount() === 1;
    }

    /** @return list<array<string, mixed>> Sprint 26: alle niet-geannuleerde regels van hetzelfde verkochte menu */
    public function menuGroupLines(int $org, int $orderId, string $groupBin): array
    {
        return $this->db->query(
            'SELECT id, send_id, product_name, variant_name, quantity FROM POS_order_lines WHERE organization_id = ? AND order_id = ? AND menu_group = ? AND voided_at IS NULL ORDER BY id',
            [$org, $orderId, $groupBin],
        )->fetchAll();
    }

    /** @return list<int> id's van nog niet geannuleerde regels */
    public function activeLineIds(int $org, int $orderId): array
    {
        return array_map('intval', $this->db->query('SELECT id FROM POS_order_lines WHERE organization_id = ? AND order_id = ? AND voided_at IS NULL', [$org, $orderId])->fetchAll(\PDO::FETCH_COLUMN));
    }

    /**
     * Afgerekende hoeveelheid per bestelregel (verkooptickets; pro forma telt niet).
     *
     * @param list<int> $lineIds
     * @return array<int, int>
     */
    public function paidQuantities(int $org, array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }
        $rows = $this->db->query(
            "SELECT tl.order_line_id, SUM(tl.quantity) FROM POS_ticket_lines tl FORCE INDEX (ix_pos_ticket_lines_order_line)
               JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id AND t.ticket_type = 'sale'
              WHERE tl.organization_id = ? AND tl.order_line_id IN (" . implode(',', array_fill(0, count($lineIds), '?')) . ')
              GROUP BY tl.order_line_id',
            array_merge([$org], $lineIds),
        )->fetchAll(\PDO::FETCH_KEY_PAIR);
        $out = [];
        foreach ($rows as $id => $qty) {
            $out[(int) $id] = (int) $qty;
        }

        return $out;
    }

    // ---------------------------------------------------------------- gebeurtenissen

    /** @param array<string, mixed> $payload */
    public function event(int $org, int $locationId, string $type, ?int $orderId, ?int $sendId, ?int $lineId, ?int $userId, ?int $deviceId, array $payload = []): void
    {
        $this->db->query(
            'INSERT INTO POS_order_events (organization_id, location_id, order_id, send_id, line_id, type, actor_user_id, actor_device_id, payload, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$org, $locationId, $orderId, $sendId, $lineId, $type, $userId, $deviceId, $payload === [] ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $this->now()],
        );
    }

    public function maxEventId(int $locationId): int
    {
        return (int) $this->db->query('SELECT COALESCE(MAX(id), 0) FROM POS_order_events WHERE location_id = ?', [$locationId])->fetchColumn();
    }

    // ---------------------------------------------------------------- weergaven

    /** @return array<string, mixed> bestelling met verzendingen, regels, extra's en totaal */
    public function orderView(int $org, int $orderId): array
    {
        $order = $this->findOrder($org, $orderId);
        $sends = $this->db->query(
            'SELECT s.id, s.sequence, s.course, s.status, s.sent_at, s.production_area_id, a.name AS area_name
               FROM POS_order_sends s LEFT JOIN POS_production_areas a ON a.organization_id = s.organization_id AND a.id = s.production_area_id
              WHERE s.organization_id = ? AND s.order_id = ? ORDER BY s.sequence, s.id',
            [$org, $orderId],
        )->fetchAll();
        $lines = $this->linesFor($org, 'l.order_id = ?', [$orderId]);
        $total = 0;
        $outstanding = 0;
        $paid = $this->paidQuantities($org, array_column($lines, 'id'));
        foreach ($lines as $i => $line) {
            $lines[$i]['paid_quantity'] = $paid[$line['id']] ?? 0;
            if ($line['voided_at'] === null) {
                $total += $line['line_total_cents'];
                $outstanding += intdiv($line['line_total_cents'], $line['quantity']) * ($line['quantity'] - $lines[$i]['paid_quantity']);
            }
        }
        $bySend = [];
        foreach ($lines as $line) {
            $bySend[$line['send_id']][] = $line;
        }
        $table = $order['table_id'] !== null ? $this->db->query('SELECT name FROM POS_tables WHERE organization_id = ? AND id = ?', [$org, $order['table_id']])->fetchColumn() : null;
        $parts = $order['table_id'] !== null && $order['status'] === 'open' ? $this->openParts($org, (int) $order['table_id']) : [];

        return [
            'uuid' => Uuid::toString($order['uuid']),
            'number' => $order['order_number'],
            'business_date' => $order['business_date'],
            'order_type' => $order['order_type'],
            'service_mode' => $order['service_mode'],
            'table' => $order['table_id'] !== null ? ['id' => $order['table_id'], 'name' => (string) $table,
                'part' => $order['table_part'], 'display' => count($parts) > 1 ? $table . $order['table_part'] : (string) $table, 'open_parts' => $parts] : null,
            'label' => $order['label'],
            'covers' => $order['covers'],
            'status' => $order['status'],
            'is_member' => $order['is_member'],
            'member' => $this->memberSummary($org, $order['member_id'] ?? null),
            'note' => $order['note'],
            'opened_at' => $order['opened_at'],
            'total_cents' => $total,
            'outstanding_cents' => $outstanding,
            'sends' => array_map(static fn (array $s): array => [
                'id' => (int) $s['id'],
                'sequence' => (int) $s['sequence'],
                'course' => $s['course'] !== null ? (int) $s['course'] : null,
                'status' => $s['status'],
                'sent_at' => $s['sent_at'],
                'area' => $s['area_name'],
                'lines' => $bySend[(int) $s['id']] ?? [],
            ], $sends),
        ];
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    public function linesFor(int $org, string $where, array $params): array
    {
        $lines = $this->db->query(
            "SELECT l.id, l.order_id, l.send_id, l.variant_id, l.product_name, l.variant_name, l.quantity, l.unit_price_cents, l.modifiers_price_cents,
                    l.tax_label, l.tax_rate_basis_points, l.note, l.voided_at, l.void_reason, l.price_source, l.token_count, l.is_prepaid, l.is_deposit,
                    l.menu_id, l.menu_group, l.menu_name
               FROM POS_order_lines l WHERE l.organization_id = ? AND $where ORDER BY l.id",
            array_merge([$org], $params),
        )->fetchAll();
        if ($lines === []) {
            return [];
        }
        $ids = array_map(static fn (array $l): int => (int) $l['id'], $lines);
        $mods = $this->db->query(
            'SELECT line_id, modifier_id, name, price_delta_cents FROM POS_order_line_modifiers WHERE organization_id = ? AND line_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_merge([$org], $ids),
        )->fetchAll();
        $modsByLine = [];
        foreach ($mods as $m) {
            $modsByLine[(int) $m['line_id']][] = ['id' => (int) $m['modifier_id'], 'name' => $m['name'], 'price_delta_cents' => (int) $m['price_delta_cents']];
        }

        return array_map(static function (array $l) use ($modsByLine): array {
            $unit = (int) $l['unit_price_cents'] + (int) $l['modifiers_price_cents'];

            return [
                'id' => (int) $l['id'],
                'order_id' => (int) $l['order_id'],
                'send_id' => (int) $l['send_id'],
                'variant_id' => (int) $l['variant_id'],
                'product_name' => $l['product_name'],
                'variant_name' => $l['variant_name'],
                'quantity' => (int) $l['quantity'],
                'unit_price_cents' => (int) $l['unit_price_cents'],
                'modifiers_price_cents' => (int) $l['modifiers_price_cents'],
                'line_total_cents' => $unit * (int) $l['quantity'],
                'tax_label' => $l['tax_label'],
                'tax_rate_basis_points' => (int) $l['tax_rate_basis_points'],
                'note' => $l['note'],
                'modifiers' => $modsByLine[(int) $l['id']] ?? [],
                'voided_at' => $l['voided_at'],
                'void_reason' => $l['void_reason'],
                'price_source' => $l['price_source'],
                'token_count' => $l['token_count'] !== null ? (int) $l['token_count'] : null,
                'is_prepaid' => (bool) $l['is_prepaid'],
                'is_deposit' => (bool) $l['is_deposit'],
                'menu' => $l['menu_group'] !== null ? ['id' => (int) $l['menu_id'], 'group' => Uuid::toString($l['menu_group']), 'name' => $l['menu_name']] : null,
            ];
        }, $lines);
    }

    /**
     * Meest verkochte producten van de vestiging (stuks, niet-geannuleerde regels) sinds $since.
     *
     * Sprint 18: FORCE INDEX (PRIMARY) op de varianten. Anders koos MariaDB de index op product en las
     * het per bestelregel alle varianten (een jaar data: 186 → ± 18 ms).
     *
     * @return list<int> product-id's, meest verkocht eerst
     */
    public function bestSellers(int $org, int $locationId, string $since, int $limit): array
    {
        $rows = $this->db->query(
            'SELECT v.product_id, SUM(l.quantity) AS qty
               FROM POS_order_lines l
               JOIN POS_orders o ON o.organization_id = l.organization_id AND o.id = l.order_id
               JOIN POS_product_variants v FORCE INDEX (PRIMARY) ON v.organization_id = l.organization_id AND v.id = l.variant_id
              WHERE l.organization_id = ? AND o.location_id = ? AND l.voided_at IS NULL AND l.created_at >= ?
              GROUP BY v.product_id ORDER BY qty DESC, v.product_id LIMIT ' . max(1, min(50, $limit)),
            [$org, $locationId, $since],
        )->fetchAll();

        return array_map(static fn (array $r): int => (int) $r['product_id'], $rows);
    }

    /** @return array<string, mixed> zones, tafels met open bestelling, en open toog-/meeneembestellingen */
    public function floorOverview(int $org, int $locationId): array
    {
        $areas = $this->db->query('SELECT id, name FROM POS_floor_areas WHERE organization_id = ? AND location_id = ? AND is_active = 1 ORDER BY sort_order, name', [$org, $locationId])->fetchAll();
        $tables = $this->db->query(
            'SELECT t.id, t.floor_area_id, t.name, t.seats, t.qr_enabled FROM POS_tables t
               JOIN POS_floor_areas a ON a.organization_id = t.organization_id AND a.id = t.floor_area_id AND a.is_active = 1
              WHERE t.organization_id = ? AND t.location_id = ? AND t.is_active = 1 ORDER BY t.sort_order, t.name',
            [$org, $locationId],
        )->fetchAll();
        $orders = $this->db->query(
            "SELECT o.id, o.uuid, o.order_number, o.order_type, o.table_id, o.table_part, o.label, o.covers, o.opened_at,
                    COALESCE((SELECT SUM((l.unit_price_cents + l.modifiers_price_cents) * l.quantity) FROM POS_order_lines l
                               WHERE l.organization_id = o.organization_id AND l.order_id = o.id AND l.voided_at IS NULL), 0) AS total_cents,
                    (SELECT COUNT(*) FROM POS_order_sends s WHERE s.organization_id = o.organization_id AND s.order_id = o.id AND s.status = 'ready') AS ready_sends,
                    (SELECT MAX(s.sent_at) FROM POS_order_sends s WHERE s.organization_id = o.organization_id AND s.order_id = o.id) AS last_sent_at,
                    COALESCE((SELECT SUM((l.unit_price_cents + l.modifiers_price_cents) * GREATEST(CAST(l.quantity AS SIGNED) - COALESCE((
                                  SELECT SUM(tl.quantity) FROM POS_ticket_lines tl FORCE INDEX (ix_pos_ticket_lines_order_line)
                                    JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id AND t.ticket_type = 'sale'
                                   WHERE tl.organization_id = l.organization_id AND tl.order_line_id = l.id), 0), 0))
                               FROM POS_order_lines l
                              WHERE l.organization_id = o.organization_id AND l.order_id = o.id AND l.voided_at IS NULL), 0) AS outstanding_cents
               FROM POS_orders o WHERE o.organization_id = ? AND o.location_id = ? AND o.status = 'open' ORDER BY o.table_part, o.opened_at",
            [$org, $locationId],
        )->fetchAll();

        $summary = static fn (array $o): array => [
            'uuid' => Uuid::toString($o['uuid']),
            'number' => (int) $o['order_number'],
            'order_type' => $o['order_type'],
            'covers' => $o['covers'] !== null ? (int) $o['covers'] : null,
            'part' => $o['table_part'],
            'label' => $o['label'],
            'opened_at' => $o['opened_at'],
            'total_cents' => (int) $o['total_cents'],
            // Nog niet afgerekend (na een deelbetaling kleiner dan het totaal).
            'outstanding_cents' => (int) $o['outstanding_cents'],
            'ready' => (int) $o['ready_sends'] > 0,
            // Tijdstip van de laatste verzending (UTC), voor "x min geleden" op de tafeltegel.
            'last_sent_at' => $o['last_sent_at'] !== null ? substr((string) $o['last_sent_at'], 0, 19) : null,
        ];
        $byTable = [];
        $other = [];
        foreach ($orders as $o) {
            if ($o['table_id'] !== null) {
                $byTable[(int) $o['table_id']][] = $summary($o);
            } else {
                $other[] = $summary($o);
            }
        }

        return [
            'areas' => array_map(static fn (array $a): array => ['id' => (int) $a['id'], 'name' => $a['name']], $areas),
            'tables' => array_map(static fn (array $t): array => [
                'id' => (int) $t['id'], 'area_id' => (int) $t['floor_area_id'], 'name' => $t['name'], 'seats' => (int) $t['seats'],
                // Sprint 14: 'orders' = alle open delen (A, B …); 'order' = het eerste, zoals vroeger.
                'order' => $byTable[(int) $t['id']][0] ?? null,
                'orders' => $byTable[(int) $t['id']] ?? [],
                'qr_enabled' => (bool) $t['qr_enabled'],
            ], $tables),
            'counter_orders' => $other,
        ];
    }

    public function floorFingerprint(int $org, int $locationId): string
    {
        $row = $this->db->query(
            'SELECT (SELECT COALESCE(MAX(updated_at), 0) FROM POS_tables WHERE organization_id = ? AND location_id = ?) AS t,
                    (SELECT COALESCE(MAX(updated_at), 0) FROM POS_floor_areas WHERE organization_id = ? AND location_id = ?) AS a,
                    (SELECT COUNT(*) FROM POS_tables WHERE organization_id = ? AND location_id = ?) AS c',
            [$org, $locationId, $org, $locationId, $org, $locationId],
        )->fetch();

        return $row['t'] . '|' . $row['a'] . '|' . $row['c'];
    }

    /**
     * Actieve verzendingen voor een keukenscherm.
     *
     * @param list<int>|null $areaIds null = alle afdelingen
     * @return list<array<string, mixed>>
     */
    // Sprint 18 (P2): vertrekt van de open bestellingen (index op status). Rondes die nooit op een
    // keukenscherm zijn afgevinkt, blijven 'new'; die worden zo niet meer allemaal doorlopen.
    // De telling van tafeldelen gebruikt de index op open_table_id; MariaDB koos anders de index op
    // organisatie en las per ronde alle bestellingen (een jaar: 139 → 0,6 ms).
    public function kdsSends(int $org, int $locationId, ?array $areaIds): array
    {
        $params = [$org, $locationId];
        $areaFilter = 's.production_area_id IS NOT NULL';
        if ($areaIds !== null) {
            if ($areaIds === []) {
                return [];
            }
            $areaFilter = 's.production_area_id IN (' . implode(',', array_fill(0, count($areaIds), '?')) . ')';
            $params = array_merge($params, $areaIds);
        }
        $sends = $this->db->query(
            "SELECT s.id, s.order_id, s.sequence, s.course, s.status, s.sent_at, s.status_changed_at, s.production_area_id,
                    a.name AS area_name, o.order_number, o.order_type, o.service_mode, o.label, t.name AS table_name, o.table_part,
                    (SELECT COUNT(*) FROM POS_orders p FORCE INDEX (uq_pos_orders_open_table_part) WHERE p.organization_id = o.organization_id AND p.open_table_id = o.table_id) AS parts
               FROM POS_orders o
               STRAIGHT_JOIN POS_order_sends s ON s.organization_id = o.organization_id AND s.order_id = o.id
               LEFT JOIN POS_tables t ON t.organization_id = o.organization_id AND t.id = o.table_id
               LEFT JOIN POS_production_areas a ON a.organization_id = s.organization_id AND a.id = s.production_area_id
              WHERE o.organization_id = ? AND o.location_id = ? AND o.status = 'open'
                AND s.status IN ('new', 'in_progress', 'ready') AND $areaFilter
              ORDER BY s.sent_at, s.id LIMIT 200",
            $params,
        )->fetchAll();
        if ($sends === []) {
            return [];
        }
        $ids = array_map(static fn (array $s): int => (int) $s['id'], $sends);
        $lines = $this->linesFor($org, 'l.send_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);
        $bySend = [];
        foreach ($lines as $l) {
            $bySend[$l['send_id']][] = [
                'id' => $l['id'], 'quantity' => $l['quantity'], 'product_name' => $l['product_name'], 'variant_name' => $l['variant_name'],
                'modifiers' => array_column($l['modifiers'], 'name'), 'note' => $l['note'], 'voided' => $l['voided_at'] !== null,
            ];
        }

        return array_map(static fn (array $s): array => [
            'id' => (int) $s['id'],
            'order_number' => (int) $s['order_number'],
            'order_type' => $s['order_type'],
            'service_mode' => $s['service_mode'],
            'table' => $s['table_name'] !== null && (int) $s['parts'] > 1 ? $s['table_name'] . $s['table_part'] : $s['table_name'],
            'label' => $s['label'],
            'area' => $s['area_name'],
            'sequence' => (int) $s['sequence'],
            'course' => $s['course'] !== null ? (int) $s['course'] : null,
            'status' => $s['status'],
            'sent_at' => $s['sent_at'],
            'lines' => $bySend[(int) $s['id']] ?? [],
        ], $sends);
    }

    /** @return list<int>|null afdelingen van een keukenscherm (null = geen keuze = alle) */
    public function deviceAreas(int $org, int $deviceId): ?array
    {
        $ids = array_map('intval', $this->db->query('SELECT production_area_id FROM POS_device_production_areas WHERE organization_id = ? AND device_id = ?', [$org, $deviceId])->fetchAll(\PDO::FETCH_COLUMN));

        return $ids === [] ? null : $ids;
    }

    // ---------------------------------------------------------------- catalogusgegevens voor verkoop

    /** @return array<string, mixed>|null variant + product + vestigingsinstelling */
    public function variantForSale(int $org, int $variantId, int $locationId, ?int $eventId = null): ?array
    {
        $row = $this->db->query(
            "SELECT v.id, v.name AS variant_name, v.price_cents, v.take_away_price_cents, v.status AS variant_status,
                    v.token_count, v.member_price_cents,
                    p.id AS product_id, p.name AS product_name, p.status AS product_status, p.production_area_id,
                    p.tax_label_eat_in, p.tax_label_take_away, p.is_token_card, p.only_in_events, p.is_deposit, c.is_active AS category_active,
                    s.price_cents AS location_price_cents, s.is_available,
                    ep.variant_id AS in_event, ep.price_cents AS event_price_cents
               FROM POS_product_variants v
               JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
               JOIN POS_categories c ON c.organization_id = p.organization_id AND c.id = p.category_id
               LEFT JOIN POS_variant_location_settings s ON s.variant_id = v.id AND s.location_id = ?
               LEFT JOIN POS_event_prices ep ON ep.event_id = ? AND ep.variant_id = v.id
              WHERE v.organization_id = ? AND v.id = ?",
            [$locationId, $eventId ?? 0, $org, $variantId],
        )->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<int, array{min: int, max: int, name: string, modifiers: array<int, array{name: string, price_delta_cents: int}>}> */
    public function modifierGroupsForProduct(int $org, int $productId): array
    {
        $rows = $this->db->query(
            "SELECT g.id AS group_id, g.name AS group_name, g.min_select, g.max_select, m.id, m.name, m.price_delta_cents
               FROM POS_product_modifier_groups pg
               JOIN POS_modifier_groups g ON g.organization_id = pg.organization_id AND g.id = pg.group_id AND g.is_active = 1
               JOIN POS_modifiers m ON m.organization_id = g.organization_id AND m.group_id = g.id AND m.status = 'active'
              WHERE pg.organization_id = ? AND pg.product_id = ?",
            [$org, $productId],
        )->fetchAll();
        $groups = [];
        foreach ($rows as $r) {
            $gid = (int) $r['group_id'];
            $groups[$gid] ??= ['min' => (int) $r['min_select'], 'max' => (int) $r['max_select'], 'name' => $r['group_name'], 'modifiers' => []];
            $groups[$gid]['modifiers'][(int) $r['id']] = ['name' => $r['name'], 'price_delta_cents' => (int) $r['price_delta_cents']];
        }

        return $groups;
    }

    /** Sprint 12: korte weergave van het lid van een bestelling (zoals aan de kassa). @return array<string, mixed>|null */
    private function memberSummary(int $org, ?int $memberId): ?array
    {
        if ($memberId === null) {
            return null;
        }
        $m = $this->db->query('SELECT m.id, m.number, m.first_name, m.last_name, m.valid_until, m.status, m.token_balance, o.member_digital_tokens
            FROM POS_members m JOIN POS_organizations o ON o.id = m.organization_id WHERE m.organization_id = ? AND m.id = ?', [$org, $memberId])->fetch();
        if ($m === false) {
            return null;
        }
        $today = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('Y-m-d');

        return ['id' => (int) $m['id'], 'number' => (int) $m['number'], 'name' => $m['first_name'] . ' ' . mb_strtoupper(mb_substr((string) $m['last_name'], 0, 1)) . '.',
            'valid_until' => $m['valid_until'], 'valid' => $m['status'] === 'active' && $m['valid_until'] !== null && $m['valid_until'] >= $today]
            + ((int) $m['member_digital_tokens'] === 1 ? ['token_balance' => (int) $m['token_balance']] : []);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function castOrder(array $row): array
    {
        foreach (['id', 'organization_id', 'location_id', 'order_number', 'table_id', 'covers'] as $k) {
            if ($row[$k] !== null) {
                $row[$k] = (int) $row[$k];
            }
        }
        $row['is_member'] = (bool) ($row['is_member'] ?? false);
        $row['member_id'] = isset($row['member_id']) ? (int) $row['member_id'] : null;

        return $row;
    }
}
