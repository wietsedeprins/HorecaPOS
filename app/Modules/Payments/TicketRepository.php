<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Uuid;
use PDO;

/**
 * SQL voor tickets. Een uitgegeven ticket wordt nooit gewijzigd of verwijderd.
 */
final class TicketRepository
{
    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    public function now(): string
    {
        return SystemClock::toDb($this->clock->now());
    }

    /** Doorlopend nummer per vestiging en teller (sale, refund, proforma, z), zonder gaten. */
    public function nextNumber(int $locationId, string $counter): int
    {
        $this->db->query('INSERT IGNORE INTO POS_ticket_counters (location_id, counter, last_number) VALUES (?, ?, 0)', [$locationId, $counter]);
        $this->db->query('UPDATE POS_ticket_counters SET last_number = LAST_INSERT_ID(last_number + 1) WHERE location_id = ? AND counter = ?', [$locationId, $counter]);

        return (int) $this->db->pdo()->query('SELECT LAST_INSERT_ID()')->fetchColumn();
    }

    /** @param array<string, mixed> $t */
    public function insertTicket(array $t): int
    {
        $this->db->query(
            'INSERT INTO POS_tickets (uuid, organization_id, location_id, business_date, ticket_type, number, refund_of_ticket_id, gross_cents, discount_cents, total_cents,
                    rounding_cents, tip_cents, reason, approved_by_user_id, cash_session_id, issued_by_user_id, issued_by_device_id, issued_at, journal_seq, fiscal_mode, vat_regime, event_id,
                    offline_ref, sold_at, offline_flags)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$t['uuid'], $t['organization_id'], $t['location_id'], $t['business_date'], $t['ticket_type'], $t['number'], $t['refund_of_ticket_id'],
                $t['gross_cents'], $t['discount_cents'], $t['total_cents'], $t['rounding_cents'], $t['tip_cents'], $t['reason'], $t['approved_by_user_id'],
                $t['cash_session_id'], $t['issued_by_user_id'], $t['issued_by_device_id'], $this->now(), $t['journal_seq'], $t['fiscal_mode'], $t['vat_regime'] ?? null, $t['event_id'] ?? null,
                $t['offline_ref'] ?? null, $t['sold_at'] ?? null, $t['offline_flags'] ?? null],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $l */
    public function insertLine(int $org, int $ticketId, array $l): int
    {
        $this->db->query(
            'INSERT INTO POS_ticket_lines (organization_id, ticket_id, order_line_id, refund_of_ticket_line_id, quantity, product_name, variant_name, modifiers_text,
                    unit_gross_cents, gross_cents, discount_cents, total_cents, tax_label, tax_rate_basis_points)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$org, $ticketId, $l['order_line_id'], $l['refund_of_ticket_line_id'] ?? null, $l['quantity'], $l['product_name'], $l['variant_name'], $l['modifiers_text'],
                $l['unit_gross_cents'], $l['gross_cents'], $l['discount_cents'], $l['total_cents'], $l['tax_label'], $l['tax_rate_basis_points']],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $v */
    public function insertVat(int $org, int $ticketId, array $v): void
    {
        $this->db->query(
            'INSERT INTO POS_ticket_vat (organization_id, ticket_id, tax_label, tax_rate_basis_points, total_cents, net_cents, vat_cents) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$org, $ticketId, $v['tax_label'], $v['tax_rate_basis_points'], $v['total_cents'], $v['net_cents'], $v['vat_cents']],
        );
    }

    /** @param array<string, mixed> $p */
    public function insertPayment(int $org, int $ticketId, array $p): void
    {
        $this->db->query(
            'INSERT INTO POS_ticket_payments (organization_id, ticket_id, method, amount_cents, tokens, member_id, tendered_cents, change_cents, tip_cents, reference, terminal_payment_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$org, $ticketId, $p['method'], $p['amount_cents'], $p['method'] === 'tokens' ? (int) ($p['tokens'] ?? 0) : null, $p['method'] === 'tokens' ? ($p['member_id'] ?? null) : null,
                $p['tendered_cents'], $p['change_cents'], $p['tip_cents'], $p['reference'], $p['terminal_payment_id'] ?? null],
        );
    }

    // ---------------------------------------------------------------- lezen

    /** @return array<string, mixed>|null */
    public function findByUuid(string $uuidBin): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_tickets WHERE uuid = ?', [$uuidBin])->fetch();

        return $row === false ? null : $this->cast($row);
    }

    /** @return array<string, mixed>|null */
    public function find(int $org, int $id): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_tickets WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $row === false ? null : $this->cast($row);
    }

    public function memberNumber(int $org, int $memberId): ?int
    {
        $n = $this->db->query('SELECT number FROM POS_members WHERE organization_id = ? AND id = ?', [$org, $memberId])->fetchColumn();

        return $n === false ? null : (int) $n;
    }

    /** @return array<string, mixed>|null */
    public function findByNumber(int $org, int $locationId, string $type, int $number): ?array
    {
        $row = $this->db->query('SELECT * FROM POS_tickets WHERE organization_id = ? AND location_id = ? AND ticket_type = ? AND number = ?', [$org, $locationId, $type, $number])->fetch();

        return $row === false ? null : $this->cast($row);
    }

    /** @return list<array<string, mixed>> */
    public function lines(int $org, int $ticketId): array
    {
        return array_map(self::castLine(...), $this->db->query(
            'SELECT ' . self::LINE_COLUMNS . ' FROM POS_ticket_lines WHERE organization_id = ? AND ticket_id = ? ORDER BY id',
            [$org, $ticketId],
        )->fetchAll());
    }

    private const LINE_COLUMNS = 'id, order_line_id, refund_of_ticket_line_id, quantity, product_name, variant_name, modifiers_text, unit_gross_cents, gross_cents, discount_cents, total_cents,
                    tax_label, tax_rate_basis_points';

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castLine(array $r): array
    {
        unset($r['ticket_id']);
        foreach (['id', 'order_line_id', 'refund_of_ticket_line_id', 'quantity', 'unit_gross_cents', 'gross_cents', 'discount_cents', 'total_cents', 'tax_rate_basis_points'] as $k) {
            $r[$k] = $r[$k] !== null ? (int) $r[$k] : null;
        }

        return $r;
    }

    /** @return list<array<string, mixed>> */
    public function vat(int $org, int $ticketId): array
    {
        return array_map(self::castVat(...), $this->db->query('SELECT tax_label, tax_rate_basis_points, total_cents, net_cents, vat_cents FROM POS_ticket_vat WHERE organization_id = ? AND ticket_id = ? ORDER BY tax_label, tax_rate_basis_points', [$org, $ticketId])->fetchAll());
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castVat(array $r): array
    {
        return [
            'tax_label' => $r['tax_label'], 'tax_rate_basis_points' => (int) $r['tax_rate_basis_points'],
            'total_cents' => (int) $r['total_cents'], 'net_cents' => (int) $r['net_cents'], 'vat_cents' => (int) $r['vat_cents'],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function payments(int $org, int $ticketId): array
    {
        return array_map(self::castPayment(...),
            $this->db->query('SELECT method, amount_cents, tokens, member_id, tendered_cents, change_cents, tip_cents, reference FROM POS_ticket_payments WHERE organization_id = ? AND ticket_id = ? ORDER BY id', [$org, $ticketId])->fetchAll());
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castPayment(array $r): array
    {
        // 'tokens' alleen bij een drankkaartbetaling (Sprint 9): zo blijft de journaalinhoud van oudere tickets ongewijzigd.
        return [
            'method' => $r['method'], 'amount_cents' => (int) $r['amount_cents'],
            'tendered_cents' => $r['tendered_cents'] !== null ? (int) $r['tendered_cents'] : null,
            'change_cents' => $r['change_cents'] !== null ? (int) $r['change_cents'] : null,
            'tip_cents' => (int) $r['tip_cents'], 'reference' => $r['reference'],
        ] + ($r['method'] === 'tokens' ? ['tokens' => (int) $r['tokens']] : []) + ($r['member_id'] !== null ? ['from_balance' => true] : []);
    }

    /**
     * Canonieke journaalinhoud van een ticket, opgebouwd uit de tabellen. Zowel bij het uitgeven
     * als bij de controle gebruikt: een latere wijziging in de tickettabellen valt zo op.
     *
     * @return array<string, mixed>|null
     */
    public function journalPayload(int $org, int $ticketId): ?array
    {
        $t = $this->find($org, $ticketId);
        if ($t === null) {
            return null;
        }
        $refundOf = $t['refund_of_ticket_id'] !== null ? $this->find($org, $t['refund_of_ticket_id']) : null;

        return self::payload($t, $refundOf, $this->lines($org, $ticketId), $this->vat($org, $ticketId), $this->payments($org, $ticketId));
    }

    /**
     * Sprint 18 (P3): journaalinhoud van veel tickets tegelijk, met vijf query's in plaats van vier
     * à vijf per ticket (journaalcontrole en archief). Zelfde resultaat als journalPayload().
     *
     * @param list<int> $ticketIds
     * @return array<int, array<string, mixed>> per ticket-id (ontbrekende tickets ontbreken)
     */
    public function journalPayloads(int $org, array $ticketIds): array
    {
        $ticketIds = array_values(array_unique(array_map('intval', $ticketIds)));
        if ($ticketIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ticketIds), '?'));
        $params = array_merge([$org], $ticketIds);
        $tickets = [];
        foreach ($this->db->query("SELECT * FROM POS_tickets WHERE organization_id = ? AND id IN ($in)", $params)->fetchAll() as $row) {
            $tickets[(int) $row['id']] = $this->cast($row);
        }
        $refundIds = array_values(array_unique(array_filter(array_map(static fn (array $t) => $t['refund_of_ticket_id'], $tickets), static fn ($v) => $v !== null)));
        $originals = [];
        if ($refundIds !== []) {
            foreach ($this->db->query('SELECT * FROM POS_tickets WHERE organization_id = ? AND id IN (' . implode(',', array_fill(0, count($refundIds), '?')) . ')', array_merge([$org], $refundIds))->fetchAll() as $row) {
                $originals[(int) $row['id']] = $this->cast($row);
            }
        }
        $lines = $vat = $payments = array_fill_keys(array_keys($tickets), []);
        foreach ($this->db->query('SELECT ticket_id, ' . self::LINE_COLUMNS . " FROM POS_ticket_lines WHERE organization_id = ? AND ticket_id IN ($in) ORDER BY ticket_id, id", $params)->fetchAll() as $r) {
            $lines[(int) $r['ticket_id']][] = self::castLine($r);
        }
        foreach ($this->db->query("SELECT ticket_id, tax_label, tax_rate_basis_points, total_cents, net_cents, vat_cents FROM POS_ticket_vat WHERE organization_id = ? AND ticket_id IN ($in) ORDER BY ticket_id, tax_label, tax_rate_basis_points", $params)->fetchAll() as $r) {
            $vat[(int) $r['ticket_id']][] = self::castVat($r);
        }
        foreach ($this->db->query("SELECT ticket_id, method, amount_cents, tokens, member_id, tendered_cents, change_cents, tip_cents, reference FROM POS_ticket_payments WHERE organization_id = ? AND ticket_id IN ($in) ORDER BY ticket_id, id", $params)->fetchAll() as $r) {
            $payments[(int) $r['ticket_id']][] = self::castPayment($r);
        }
        $out = [];
        foreach ($tickets as $id => $t) {
            $refundOf = $t['refund_of_ticket_id'] !== null ? ($originals[$t['refund_of_ticket_id']] ?? null) : null;
            $out[$id] = self::payload($t, $refundOf, $lines[$id], $vat[$id], $payments[$id]);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $t
     * @param array<string, mixed>|null $refundOf
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $vat
     * @param list<array<string, mixed>> $payments
     * @return array<string, mixed>
     */
    private static function payload(array $t, ?array $refundOf, array $lines, array $vat, array $payments): array
    {
        return [
            'ticket' => [
                'uuid' => Uuid::toString($t['uuid']), 'type' => $t['ticket_type'], 'number' => $t['number'], 'business_date' => $t['business_date'],
                'issued_at' => $t['issued_at'], 'refund_of' => $refundOf !== null ? $refundOf['number'] : null,
                'gross_cents' => $t['gross_cents'], 'discount_cents' => $t['discount_cents'], 'total_cents' => $t['total_cents'],
                'rounding_cents' => $t['rounding_cents'], 'tip_cents' => $t['tip_cents'], 'reason' => $t['reason'], 'approved_by' => $t['approved_by_user_id'],
                'cash_session_id' => $t['cash_session_id'], 'user_id' => $t['issued_by_user_id'], 'device_id' => $t['issued_by_device_id'], 'fiscal_mode' => $t['fiscal_mode'],
            ],
            'lines' => array_map(static fn (array $l): array => [
                'order_line_id' => $l['order_line_id'], 'refund_of_line' => $l['refund_of_ticket_line_id'], 'quantity' => $l['quantity'],
                'name' => trim($l['product_name'] . ' ' . ($l['variant_name'] ?? '')), 'modifiers' => $l['modifiers_text'],
                'unit_gross_cents' => $l['unit_gross_cents'], 'gross_cents' => $l['gross_cents'], 'discount_cents' => $l['discount_cents'],
                'total_cents' => $l['total_cents'], 'tax_label' => $l['tax_label'], 'tax_rate_basis_points' => $l['tax_rate_basis_points'],
            ], $lines),
            'vat' => $vat,
            'payments' => $payments,
        ];
    }

    /** @return array<int, array{quantity: int, gross_cents: int, total_cents: int}> per oorspronkelijke ticketregel */
    public function refunded(int $org, array $ticketLineIds): array
    {
        if ($ticketLineIds === []) {
            return [];
        }
        $rows = $this->db->query(
            'SELECT refund_of_ticket_line_id AS id, SUM(quantity) AS q, SUM(gross_cents) AS g, SUM(total_cents) AS t FROM POS_ticket_lines
              WHERE organization_id = ? AND refund_of_ticket_line_id IN (' . implode(',', array_fill(0, count($ticketLineIds), '?')) . ') GROUP BY refund_of_ticket_line_id',
            array_merge([$org], $ticketLineIds),
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = ['quantity' => (int) $r['q'], 'gross_cents' => (int) $r['g'], 'total_cents' => (int) $r['t']];
        }

        return $out;
    }

    /**
     * Vakjes per stuk van bestelregels (alleen regels die met een drankkaart betaald kunnen worden).
     *
     * @param list<int> $orderLineIds
     * @return array<int, int> order_line_id => vakjes per stuk
     */
    public function tokenCounts(int $org, array $orderLineIds): array
    {
        if ($orderLineIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->db->query(
            'SELECT id, token_count FROM POS_order_lines WHERE organization_id = ? AND is_prepaid = 0 AND token_count IS NOT NULL AND id IN (' . implode(',', array_fill(0, count($orderLineIds), '?')) . ')',
            array_merge([$org], $orderLineIds),
        )->fetchAll() as $r) {
            $out[(int) $r['id']] = (int) $r['token_count'];
        }

        return $out;
    }

    /**
     * Bestelregels voor afrekenen, met de bestelling. Vergrendelt de bestellingen (FOR UPDATE)
     * t.o.v. gelijktijdig annuleren.
     *
     * @param list<int> $lineIds
     * @return array<int, array<string, mixed>>
     */
    public function orderLinesForCheckout(int $org, array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($lineIds), '?'));
        $orderIds = $this->db->query("SELECT DISTINCT order_id FROM POS_order_lines WHERE organization_id = ? AND id IN ($in)", array_merge([$org], $lineIds))->fetchAll(PDO::FETCH_COLUMN);
        if ($orderIds !== []) {
            $this->db->query('SELECT id FROM POS_orders WHERE organization_id = ? AND id IN (' . implode(',', array_fill(0, count($orderIds), '?')) . ') ORDER BY id FOR UPDATE', array_merge([$org], $orderIds));
        }
        $rows = $this->db->query(
            "SELECT l.id, l.order_id, l.product_name, l.variant_name, l.quantity, l.unit_price_cents, l.modifiers_price_cents, l.tax_label, l.tax_rate_basis_points, l.voided_at,
                    l.token_count, l.is_prepaid,
                    o.location_id, o.status AS order_status, o.order_number,
                    (SELECT GROUP_CONCAT(m.name ORDER BY m.modifier_id SEPARATOR ', ') FROM POS_order_line_modifiers m WHERE m.organization_id = l.organization_id AND m.line_id = l.id) AS modifiers_text
               FROM POS_order_lines l JOIN POS_orders o ON o.organization_id = l.organization_id AND o.id = l.order_id
              WHERE l.organization_id = ? AND l.id IN ($in)",
            array_merge([$org], $lineIds),
        )->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = $r;
        }

        return $out;
    }

    /**
     * @return list<int> id's van bestelregels met nog openstaande hoeveelheid
     *
     * Sprint 18 (P1): FORCE INDEX, anders kiest MariaDB met verouderde statistieken soms
     * (organization_id, id) en doorzoekt het alle ticketregels van de vereniging.
     */
    public function unpaidLineIds(int $org, int $orderId): array
    {
        return array_map('intval', $this->db->query(
            "SELECT l.id FROM POS_order_lines l
              WHERE l.organization_id = ? AND l.order_id = ? AND l.voided_at IS NULL
                AND l.quantity > COALESCE((SELECT SUM(tl.quantity) FROM POS_ticket_lines tl FORCE INDEX (ix_pos_ticket_lines_order_line) JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id AND t.ticket_type = 'sale'
                                            WHERE tl.organization_id = l.organization_id AND tl.order_line_id = l.id), 0)
              ORDER BY l.id",
            [$org, $orderId],
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    public function zExists(int $locationId, string $businessDate): bool
    {
        return $this->db->query('SELECT 1 FROM POS_z_reports WHERE location_id = ? AND business_date = ?', [$locationId, $businessDate])->fetchColumn() !== false;
    }

    /**
     * Sprint 18: STRAIGHT_JOIN zodat MariaDB bij de tickets begint (nieuwste eerst, LIMIT). Anders
     * begon het soms bij de gebruikers en sorteerde het alle tickets (een jaar: 172 → 2 ms).
     *
     * @return list<array<string, mixed>> tickets (kort) van een vestiging, nieuwste eerst
     */
    public function list(int $org, int $locationId, ?string $businessDate, int $limit = 200): array
    {
        $params = [$org, $locationId];
        $where = '';
        if ($businessDate !== null) {
            $where = ' AND t.business_date = ?';
            $params[] = $businessDate;
        }
        $rows = $this->db->query(
            "SELECT t.id, t.uuid, t.ticket_type, t.number, t.business_date, t.issued_at, t.total_cents, t.rounding_cents, t.tip_cents, t.discount_cents, u.display_name AS issued_by,
                    (SELECT GROUP_CONCAT(DISTINCT p.method ORDER BY p.method) FROM POS_ticket_payments p WHERE p.organization_id = t.organization_id AND p.ticket_id = t.id) AS methods
               FROM POS_tickets t STRAIGHT_JOIN POS_users u ON u.organization_id = t.organization_id AND u.id = t.issued_by_user_id
              WHERE t.organization_id = ? AND t.location_id = ?$where ORDER BY t.id DESC LIMIT " . max(1, min($limit, 500)),
            $params,
        )->fetchAll();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'uuid' => Uuid::toString($r['uuid']), 'type' => $r['ticket_type'], 'number' => (int) $r['number'],
            'business_date' => $r['business_date'], 'issued_at' => $r['issued_at'], 'total_cents' => (int) $r['total_cents'],
            'paid_cents' => (int) $r['total_cents'] + (int) $r['rounding_cents'], 'tip_cents' => (int) $r['tip_cents'],
            'discount_cents' => (int) $r['discount_cents'], 'issued_by' => $r['issued_by'], 'methods' => $r['methods'] !== null ? explode(',', $r['methods']) : [],
        ], $rows);
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function cast(array $row): array
    {
        foreach (['id', 'organization_id', 'location_id', 'number', 'refund_of_ticket_id', 'gross_cents', 'discount_cents', 'total_cents', 'rounding_cents', 'tip_cents',
            'approved_by_user_id', 'cash_session_id', 'issued_by_user_id', 'issued_by_device_id', 'journal_seq', 'event_id'] as $k) {
            if (($row[$k] ?? null) !== null) {
                $row[$k] = (int) $row[$k];
            }
        }

        return $row;
    }
}
