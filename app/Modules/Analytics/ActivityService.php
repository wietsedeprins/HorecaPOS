<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Uuid;

/**
 * Onderdeel E (uitbater): wie deed wat. Leest de bestaande gebeurtenissen (POS_order_events),
 * verzendingen, regels, tickets en de audit-log; geen nieuwe opslag.
 */
final class ActivityService
{
    private const LIMIT = 1000;

    /** Soorten om op te filteren → gebeurtenissen (bestellingen) en audit-acties. */
    public const GROUPS = [
        'orders' => ['events' => ['order.opened', 'send.created', 'order.moved', 'order.member', 'order.merged', 'order.merged_in', 'send.status'], 'audit' => ['print.reprint']],
        'voids' => ['events' => ['line.voided', 'order.cancelled'], 'audit' => ['approval.failed']],
        'payments' => ['events' => ['order.paid', 'order.closed'], 'audit' => ['ticket.refund', 'ticket.discount', 'terminal.refund', 'terminal.payment_resolved']],
        'cash' => ['events' => [], 'audit' => ['cash.paid_in', 'cash.paid_out', 'cash.no_sale', 'cash.opened', 'cash.closed', 'report.z']],
        'staff' => ['events' => [], 'audit' => ['auth.pin.succeeded', 'auth.staff.locked', 'catalog.availability.changed']],
    ];

    public function __construct(
        private Database $db,
        private AnalyticsService $analytics,
    ) {
    }

    /**
     * @param array{from: string, to: string, user_id?: ?int, table?: ?string, group?: ?string} $f
     * @return array<string, mixed>
     */
    public function search(int $org, int $loc, array $f): array
    {
        [$fromUtc, $toUtc] = $this->analytics->utcBounds($org, $loc, $f['from'], $f['to']);
        $group = $f['group'] ?? null;
        $events = $group !== null ? self::GROUPS[$group]['events'] : array_merge(...array_column(self::GROUPS, 'events'));
        $audits = $group !== null ? self::GROUPS[$group]['audit'] : array_merge(...array_column(self::GROUPS, 'audit'));
        $userId = $f['user_id'] ?? null;
        $table = isset($f['table']) && $f['table'] !== '' ? $f['table'] : null;
        $items = [];

        if ($events !== []) {
            $sql = 'SELECT e.id, e.type, e.created_at, e.payload, e.order_id, e.send_id, e.line_id, u.display_name AS who, d.name AS device,
                           o.order_number, o.uuid AS order_uuid, o.order_type, t.name AS table_name,
                           l.product_name, l.variant_name, l.quantity AS line_qty, l.void_reason, ap.display_name AS approver,
                           pa.name AS area
                      FROM POS_order_events e
                      LEFT JOIN POS_users u ON u.organization_id = e.organization_id AND u.id = e.actor_user_id
                      LEFT JOIN POS_devices d ON d.organization_id = e.organization_id AND d.id = e.actor_device_id
                      LEFT JOIN POS_orders o ON o.organization_id = e.organization_id AND o.id = e.order_id
                      LEFT JOIN POS_tables t ON t.organization_id = o.organization_id AND t.id = o.table_id
                      LEFT JOIN POS_order_lines l ON l.organization_id = e.organization_id AND l.id = e.line_id
                      LEFT JOIN POS_users ap ON ap.organization_id = l.organization_id AND ap.id = l.void_approved_by_user_id
                      LEFT JOIN POS_order_sends s ON s.organization_id = e.organization_id AND s.id = e.send_id
                      LEFT JOIN POS_production_areas pa ON pa.organization_id = s.organization_id AND pa.id = s.production_area_id
                     WHERE e.organization_id = ? AND e.location_id = ? AND e.created_at BETWEEN ? AND ?
                       AND e.type IN (' . implode(',', array_fill(0, count($events), '?')) . ')';
            $params = array_merge([$org, $loc, $fromUtc, $toUtc], $events);
            if ($userId !== null) {
                $sql .= ' AND e.actor_user_id = ?';
                $params[] = $userId;
            }
            if ($table !== null) {
                $sql .= ' AND t.name = ?';
                $params[] = $table;
            }
            $rows = $this->db->query($sql . ' ORDER BY e.created_at DESC, e.id DESC LIMIT ' . self::LIMIT, $params)->fetchAll();
            $ticketNumbers = $this->ticketNumbers($org, $rows);
            $tableNames = $this->tableNames($org, $loc);
            foreach ($rows as $r) {
                $items[] = [
                    'at' => $r['created_at'], 'who' => $r['who'], 'device' => $r['device'], 'type' => $r['type'],
                    'what' => self::describe($r, $ticketNumbers, $tableNames),
                    'where' => self::where($r), 'order_uuid' => $r['order_uuid'] !== null ? Uuid::toString($r['order_uuid']) : null,
                ];
            }
        }
        if ($audits !== [] && $table === null) {
            $sql = 'SELECT a.action, a.occurred_at, a.details, a.subject_type, a.subject_id, u.display_name AS who, d.name AS device
                      FROM POS_audit_log a
                      LEFT JOIN POS_users u ON u.organization_id = a.organization_id AND u.id = a.actor_user_id
                      LEFT JOIN POS_devices d ON d.organization_id = a.organization_id AND d.id = a.actor_device_id
                     WHERE a.organization_id = ? AND (a.location_id = ? OR a.location_id IS NULL) AND a.occurred_at BETWEEN ? AND ?
                       AND a.action IN (' . implode(',', array_fill(0, count($audits), '?')) . ')';
            $params = array_merge([$org, $loc, $fromUtc, $toUtc], $audits);
            if ($userId !== null) {
                $sql .= ' AND a.actor_user_id = ?';
                $params[] = $userId;
            }
            foreach ($this->db->query($sql . ' ORDER BY a.occurred_at DESC, a.id DESC LIMIT ' . self::LIMIT, $params)->fetchAll() as $r) {
                $items[] = ['at' => $r['occurred_at'], 'who' => $r['who'], 'device' => $r['device'], 'type' => $r['action'],
                    'what' => self::describeAudit($r['action'], json_decode((string) $r['details'], true) ?: []), 'where' => '', 'order_uuid' => null];
            }
        }
        usort($items, static fn (array $a, array $b): int => strcmp($b['at'], $a['at']));
        $truncated = count($items) > self::LIMIT;

        return ['from' => $f['from'], 'to' => $f['to'], 'items' => array_slice($items, 0, self::LIMIT), 'truncated' => $truncated];
    }

    /**
     * "Wie bediende welke tafel": per bestelling geopend door, wie er iets op zette, wie
     * afrekende, totaal en duur. Met $userId: alleen bestellingen waar die persoon aan meewerkte.
     *
     * @return array<string, mixed>
     */
    /**
     * Sprint 9 (B4): aanwezigheden per bedrijfsdag en per persoon, afgeleid uit wat er in de kassa
     * gebeurde (geen prikklok): eerste en laatste handeling, aanmeldingen, bestellingen en tickets.
     *
     * @return list<array<string, mixed>>
     */
    public function presence(int $org, int $loc, string $from, string $to): array
    {
        [$fromUtc, $toUtc] = $this->analytics->utcBounds($org, $loc, $from, $to);
        $l = $this->analytics->location($org, $loc);
        $tz = new \DateTimeZone($l['timezone']);
        $dayStart = (string) $l['business_day_starts_at'];
        $rows = [];
        $add = static function (array &$rows, string $at, int $userId, string $name, string $kind) use ($tz, $dayStart): void {
            $local = (new \DateTimeImmutable($at, new \DateTimeZone('UTC')))->setTimezone($tz);
            $date = $local->format('H:i:s') < $dayStart ? $local->modify('-1 day')->format('Y-m-d') : $local->format('Y-m-d');
            $k = $date . '|' . $userId;
            $rows[$k] ??= ['business_date' => $date, 'user_id' => $userId, 'name' => $name, 'first_at' => $at, 'last_at' => $at, 'logins' => 0, 'actions' => 0, 'tickets' => 0, 'sales_cents' => 0];
            $rows[$k]['first_at'] = min($rows[$k]['first_at'], $at);
            $rows[$k]['last_at'] = max($rows[$k]['last_at'], $at);
            $rows[$k][$kind]++;
        };
        foreach ($this->db->query(
            'SELECT e.created_at, e.actor_user_id, u.display_name FROM POS_order_events e JOIN POS_users u ON u.organization_id = e.organization_id AND u.id = e.actor_user_id
              WHERE e.organization_id = ? AND e.location_id = ? AND e.created_at BETWEEN ? AND ?',
            [$org, $loc, $fromUtc, $toUtc],
        )->fetchAll() as $r) {
            $add($rows, $r['created_at'], (int) $r['actor_user_id'], $r['display_name'], 'actions');
        }
        foreach ($this->db->query(
            "SELECT a.occurred_at, a.actor_user_id, u.display_name FROM POS_audit_log a JOIN POS_users u ON u.organization_id = a.organization_id AND u.id = a.actor_user_id
              WHERE a.organization_id = ? AND a.location_id = ? AND a.action = 'auth.pin.succeeded' AND a.occurred_at BETWEEN ? AND ?",
            [$org, $loc, $fromUtc, $toUtc],
        )->fetchAll() as $r) {
            $add($rows, $r['occurred_at'], (int) $r['actor_user_id'], $r['display_name'], 'logins');
        }
        foreach ($this->db->query(
            "SELECT t.issued_at, t.issued_by_user_id, t.total_cents, u.display_name FROM POS_tickets t JOIN POS_users u ON u.organization_id = t.organization_id AND u.id = t.issued_by_user_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.ticket_type = 'sale' AND t.issued_at BETWEEN ? AND ?",
            [$org, $loc, $fromUtc, $toUtc],
        )->fetchAll() as $r) {
            $add($rows, $r['issued_at'], (int) $r['issued_by_user_id'], $r['display_name'], 'tickets');
        }
        // Omzet per persoon en dag apart optellen (de lus hierboven telt alleen het aantal).
        foreach ($this->db->query(
            "SELECT t.business_date, t.issued_by_user_id, SUM(t.total_cents) s FROM POS_tickets t
              WHERE t.organization_id = ? AND t.location_id = ? AND t.ticket_type = 'sale' AND t.business_date BETWEEN ? AND ? GROUP BY t.business_date, t.issued_by_user_id",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $k = $r['business_date'] . '|' . (int) $r['issued_by_user_id'];
            if (isset($rows[$k])) {
                $rows[$k]['sales_cents'] = (int) $r['s'];
            }
        }
        $rows = array_values($rows);
        usort($rows, static fn (array $a, array $b): int => [$b['business_date'], $a['first_at']] <=> [$a['business_date'], $b['first_at']]);

        return $rows;
    }

    public function served(int $org, int $loc, string $from, string $to, ?int $userId, ?string $table): array
    {
        $sql = "SELECT o.id, o.uuid, o.order_number, o.order_type, o.status, o.opened_at, o.closed_at, t.name AS table_name, u.display_name AS opened_by, o.opened_by_user_id,
                       COALESCE((SELECT SUM((l.unit_price_cents + l.modifiers_price_cents) * l.quantity) FROM POS_order_lines l
                                  WHERE l.organization_id = o.organization_id AND l.order_id = o.id AND l.voided_at IS NULL), 0) AS total
                  FROM POS_orders o
                  LEFT JOIN POS_tables t ON t.organization_id = o.organization_id AND t.id = o.table_id
                  STRAIGHT_JOIN POS_users u ON u.organization_id = o.organization_id AND u.id = o.opened_by_user_id
                 WHERE o.organization_id = ? AND o.location_id = ? AND o.business_date BETWEEN ? AND ?";
        // Sprint 18: STRAIGHT_JOIN: anders begon MariaDB soms bij de gebruikers (1 maand: 45 → 10 ms).
        $params = [$org, $loc, $from, $to];
        if ($table !== null && $table !== '') {
            $sql .= ' AND t.name = ?';
            $params[] = $table;
        }
        $orders = $this->db->query($sql . ' ORDER BY o.opened_at DESC LIMIT 500', $params)->fetchAll();
        if ($orders === []) {
            return ['from' => $from, 'to' => $to, 'orders' => []];
        }
        $ids = array_map(static fn (array $o): int => (int) $o['id'], $orders);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $senders = [];
        foreach ($this->db->query(
            "SELECT b.order_id, b.sent_by_user_id uid, u.display_name, COUNT(*) n FROM POS_order_batches b JOIN POS_users u ON u.organization_id = b.organization_id AND u.id = b.sent_by_user_id
              WHERE b.organization_id = ? AND b.order_id IN ($in) GROUP BY b.order_id, b.sent_by_user_id, u.display_name ORDER BY MIN(b.sent_at)",
            array_merge([$org], $ids),
        )->fetchAll() as $r) {
            $senders[(int) $r['order_id']][(int) $r['uid']] = $r['display_name'];
        }
        $payers = [];
        foreach ($this->db->query(
            // Sprint 18: vaste volgorde (bestelregels → ticketregels → tickets); anders begon MariaDB soms
            // bij de gebruikers en las het alle tickets (1 maand: 215 → 5 ms).
            "SELECT DISTINCT ol.order_id, t.issued_by_user_id uid, u.display_name, t.number FROM POS_order_lines ol
               STRAIGHT_JOIN POS_ticket_lines tl FORCE INDEX (ix_pos_ticket_lines_order_line) ON tl.organization_id = ol.organization_id AND tl.order_line_id = ol.id
               STRAIGHT_JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id AND t.ticket_type = 'sale'
               STRAIGHT_JOIN POS_users u ON u.organization_id = t.organization_id AND u.id = t.issued_by_user_id
              WHERE ol.organization_id = ? AND ol.order_id IN ($in) ORDER BY t.number",
            array_merge([$org], $ids),
        )->fetchAll() as $r) {
            $payers[(int) $r['order_id']]['users'][(int) $r['uid']] = $r['display_name'];
            $payers[(int) $r['order_id']]['tickets'][] = (int) $r['number'];
        }
        $out = [];
        foreach ($orders as $o) {
            $id = (int) $o['id'];
            $involved = array_keys(($senders[$id] ?? []) + ($payers[$id]['users'] ?? []));
            $involved[] = (int) $o['opened_by_user_id'];
            if ($userId !== null && !in_array($userId, $involved, true)) {
                continue;
            }
            $out[] = [
                'order_uuid' => Uuid::toString($o['uuid']), 'number' => (int) $o['order_number'], 'where' => self::where($o + ['order_type' => $o['order_type']]),
                'status' => $o['status'], 'opened_at' => $o['opened_at'], 'closed_at' => $o['closed_at'], 'opened_by' => $o['opened_by'],
                'served_by' => array_values($senders[$id] ?? []), 'paid_by' => array_values($payers[$id]['users'] ?? []),
                'tickets' => array_values(array_unique($payers[$id]['tickets'] ?? [])), 'total_cents' => (int) $o['total'],
            ];
        }

        return ['from' => $from, 'to' => $to, 'orders' => $out];
    }

    /** Tijdlijn van één bestelling (tafel) met elke regel: wie verstuurde, wie annuleerde. @return array<string, mixed> */
    public function timeline(int $org, int $loc, string $orderUuid): array
    {
        if (!Uuid::isValid($orderUuid)) {
            throw HttpException::notFound();
        }
        $o = $this->db->query(
            'SELECT o.*, t.name AS table_name, u.display_name AS opened_by FROM POS_orders o
               LEFT JOIN POS_tables t ON t.organization_id = o.organization_id AND t.id = o.table_id
               JOIN POS_users u ON u.organization_id = o.organization_id AND u.id = o.opened_by_user_id
              WHERE o.organization_id = ? AND o.location_id = ? AND o.uuid = ?',
            [$org, $loc, Uuid::toBinary($orderUuid)],
        )->fetch();
        if ($o === false) {
            throw HttpException::notFound();
        }
        $lines = $this->db->query(
            "SELECT l.id, l.product_name, l.variant_name, l.quantity, l.note, l.created_at, l.voided_at, l.void_reason,
                    (l.unit_price_cents + l.modifiers_price_cents) * l.quantity AS total,
                    sb.display_name AS sent_by, vb.display_name AS voided_by, ab.display_name AS approved_by, pa.name AS area,
                    (SELECT GROUP_CONCAT(DISTINCT CONCAT('#', t.number, ' ', tu.display_name) ORDER BY t.number SEPARATOR ', ') FROM POS_ticket_lines tl FORCE INDEX (ix_pos_ticket_lines_order_line)
                       JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id AND t.ticket_type = 'sale'
                       JOIN POS_users tu ON tu.organization_id = t.organization_id AND tu.id = t.issued_by_user_id
                      WHERE tl.organization_id = l.organization_id AND tl.order_line_id = l.id) AS paid
               FROM POS_order_lines l
               JOIN POS_order_sends s ON s.organization_id = l.organization_id AND s.id = l.send_id
               JOIN POS_order_batches b ON b.organization_id = s.organization_id AND b.id = s.batch_id
               JOIN POS_users sb ON sb.organization_id = b.organization_id AND sb.id = b.sent_by_user_id
               LEFT JOIN POS_production_areas pa ON pa.organization_id = s.organization_id AND pa.id = s.production_area_id
               LEFT JOIN POS_users vb ON vb.organization_id = l.organization_id AND vb.id = l.voided_by_user_id
               LEFT JOIN POS_users ab ON ab.organization_id = l.organization_id AND ab.id = l.void_approved_by_user_id
              WHERE l.organization_id = ? AND l.order_id = ? ORDER BY l.id",
            [$org, (int) $o['id']],
        )->fetchAll();
        $events = $this->db->query(
            'SELECT e.id, e.type, e.created_at, e.payload, e.order_id, e.send_id, e.line_id, u.display_name AS who, d.name AS device,
                    NULL AS order_number, NULL AS order_type, NULL AS table_name, l.product_name, l.variant_name, l.quantity AS line_qty, l.void_reason,
                    ap.display_name AS approver, pa.name AS area
               FROM POS_order_events e
               LEFT JOIN POS_users u ON u.organization_id = e.organization_id AND u.id = e.actor_user_id
               LEFT JOIN POS_devices d ON d.organization_id = e.organization_id AND d.id = e.actor_device_id
               LEFT JOIN POS_order_lines l ON l.organization_id = e.organization_id AND l.id = e.line_id
               LEFT JOIN POS_users ap ON ap.organization_id = l.organization_id AND ap.id = l.void_approved_by_user_id
               LEFT JOIN POS_order_sends s ON s.organization_id = e.organization_id AND s.id = e.send_id
               LEFT JOIN POS_production_areas pa ON pa.organization_id = s.organization_id AND pa.id = s.production_area_id
              WHERE e.organization_id = ? AND e.order_id = ? ORDER BY e.created_at, e.id',
            [$org, (int) $o['id']],
        )->fetchAll();
        $numbers = $this->ticketNumbers($org, $events);
        $tables = $this->tableNames($org, $loc);

        return [
            'order' => ['uuid' => $orderUuid, 'number' => (int) $o['order_number'], 'where' => self::where($o), 'status' => $o['status'],
                'opened_at' => $o['opened_at'], 'closed_at' => $o['closed_at'], 'opened_by' => $o['opened_by']],
            'events' => array_map(static fn (array $e): array => ['at' => $e['created_at'], 'who' => $e['who'], 'device' => $e['device'], 'type' => $e['type'],
                'what' => self::describe($e, $numbers, $tables)], $events),
            'lines' => array_map(static fn (array $l): array => [
                'product' => $l['product_name'] . ($l['variant_name'] ? ' ' . $l['variant_name'] : ''), 'quantity' => (int) $l['quantity'], 'note' => $l['note'],
                'total_cents' => (int) $l['total'], 'area' => $l['area'], 'sent_at' => $l['created_at'], 'sent_by' => $l['sent_by'],
                'voided_at' => $l['voided_at'], 'voided_by' => $l['voided_by'], 'void_reason' => $l['void_reason'], 'approved_by' => $l['approved_by'], 'paid' => $l['paid'],
            ], $lines),
        ];
    }

    // ---------------------------------------------------------------- beschrijvingen

    /** @param array<string, mixed> $r @param array<int, int> $tickets @param array<int, string> $tables */
    private static function describe(array $r, array $tickets, array $tables): string
    {
        $p = json_decode((string) ($r['payload'] ?? ''), true) ?: [];
        $line = $r['product_name'] !== null ? $r['line_qty'] . ' × ' . $r['product_name'] . ($r['variant_name'] ? ' ' . $r['variant_name'] : '') : '';
        $status = ['new' => 'nieuw', 'in_progress' => 'in bereiding', 'ready' => 'klaar', 'served' => 'opgediend'];

        return match ($r['type']) {
            'order.opened' => 'Geopend' . (isset($p['number']) ? ' (bestelling #' . $p['number'] . ')' : ''),
            'send.created' => 'Verstuurd: ' . ($p['lines'] ?? '?') . ' regel(s)' . ($r['area'] ? ' naar ' . $r['area'] : ''),
            'send.status' => 'Status ' . ($r['area'] ?? '') . ': ' . ($status[$p['from'] ?? ''] ?? '?') . ' → ' . ($status[$p['to'] ?? ''] ?? '?'),
            'line.voided' => 'Regel geannuleerd: ' . $line . ' — "' . ($p['reason'] ?? $r['void_reason'] ?? '') . '"' . ($r['approver'] && $r['approver'] !== $r['who'] ? ' (goedgekeurd door ' . $r['approver'] . ')' : ''),
            'order.cancelled' => 'Bestelling geannuleerd — "' . ($p['reason'] ?? '') . '"',
            'order.member' => !empty($p['is_member']) ? 'Ledenprijs aangezet' : 'Ledenprijs uitgezet',
            'order.moved' => 'Verplaatst van tafel ' . ($tables[(int) ($p['from'] ?? 0)] ?? '?') . ' naar tafel ' . ($tables[(int) ($p['to'] ?? 0)] ?? '?'),
            'order.merged' => 'Samengevoegd bij een andere tafel',
            'order.merged_in' => 'Andere tafel hierbij gevoegd',
            'order.paid' => 'Deels afgerekend (ticket #' . ($tickets[(int) ($p['ticket_id'] ?? 0)] ?? '?') . ')',
            'order.closed' => 'Afgerekend (ticket #' . ($tickets[(int) ($p['ticket_id'] ?? 0)] ?? '?') . ')',
            default => $r['type'],
        };
    }

    /** @param array<string, mixed> $d */
    private static function describeAudit(string $action, array $d): string
    {
        $eur = static fn (int $c): string => '€ ' . number_format($c / 100, 2, ',', '.');

        return match ($action) {
            'ticket.refund' => 'Terugbetaling van ticket #' . ($d['refund_of'] ?? '?') . ': ' . $eur(-(int) ($d['total_cents'] ?? 0)) . ' (' . ($d['method'] ?? '') . ') — "' . ($d['reason'] ?? '') . '"',
            'ticket.discount' => 'Korting ' . $eur((int) ($d['discount_cents'] ?? 0)) . ' — "' . ($d['reason'] ?? '') . '"',
            'terminal.refund' => 'Terugbetaald op de kaart via de terminal: ' . $eur((int) ($d['amount_cents'] ?? 0)),
            'terminal.payment_resolved' => 'Terminalbetaling zonder ticket afgehandeld — "' . ($d['note'] ?? '') . '"',
            'approval.failed' => 'Foute manager-PIN bij goedkeuring' . (isset($d['what']) ? ' (' . $d['what'] . ')' : ''),
            'cash.paid_in' => 'Storting in de lade: ' . $eur((int) ($d['amount_cents'] ?? 0)) . ' — "' . ($d['reason'] ?? '') . '"',
            'cash.paid_out' => 'Opname uit de lade: ' . $eur(abs((int) ($d['amount_cents'] ?? 0))) . ' — "' . ($d['reason'] ?? '') . '"',
            'cash.no_sale' => 'Lade geopend zonder verkoop — "' . ($d['reason'] ?? '') . '"',
            'cash.opened' => 'Lade geopend met wisselgeld',
            'cash.closed' => 'Lade gesloten' . (isset($d['difference_cents']) ? ', verschil ' . $eur((int) $d['difference_cents']) : ''),
            'report.z' => 'Dag afgesloten (Z-rapport #' . ($d['number'] ?? '?') . ')',
            'print.reprint' => 'Bon opnieuw afgedrukt',
            'auth.pin.succeeded' => 'Aangemeld op de kassa',
            'auth.staff.locked' => 'Kassa vergrendeld',
            'catalog.availability.changed' => 'Uitverkocht/beschikbaar gezet',
            default => $action,
        };
    }

    /** @param array<string, mixed> $r */
    private static function where(array $r): string
    {
        if (($r['table_name'] ?? null) !== null) {
            return 'Tafel ' . $r['table_name'];
        }
        if (($r['order_type'] ?? null) === null) {
            return '';
        }

        return ($r['order_type'] === 'take_away' ? 'Meenemen' : 'Toog') . (isset($r['order_number']) && $r['order_number'] !== null ? ' #' . $r['order_number'] : '');
    }

    /** @param list<array<string, mixed>> $rows @return array<int, int> ticket-id → nummer */
    private function ticketNumbers(int $org, array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if (in_array($r['type'], ['order.paid', 'order.closed'], true)) {
                $p = json_decode((string) $r['payload'], true) ?: [];
                if (isset($p['ticket_id'])) {
                    $ids[] = (int) $p['ticket_id'];
                }
            }
        }
        if ($ids === []) {
            return [];
        }
        $ids = array_values(array_unique($ids));

        return array_map('intval', $this->db->query(
            'SELECT id, number FROM POS_tickets WHERE organization_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_merge([$org], $ids),
        )->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /** @return array<int, string> */
    private function tableNames(int $org, int $loc): array
    {
        return $this->db->query('SELECT id, name FROM POS_tables WHERE organization_id = ? AND location_id = ?', [$org, $loc])->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
}
