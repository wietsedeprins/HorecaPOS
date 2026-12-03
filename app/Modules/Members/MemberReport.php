<?php

declare(strict_types=1);

namespace App\Modules\Members;

use App\Core\Database\Database;
use DateTimeImmutable;

/**
 * Rapporten over leden (Sprint 12, Q7). Bewust geen verbruik per lid: alleen totalen.
 */
final class MemberReport
{
    public function __construct(private Database $db, private MemberService $members)
    {
    }

    /** @return array<string, mixed> */
    public function build(int $org): array
    {
        $today = $this->members->today();
        $in30 = (new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
        $c = $this->db->query("SELECT
                SUM(status = 'active' AND valid_until >= ?) AS valid,
                SUM(status = 'active' AND valid_until BETWEEN ? AND ?) AS expiring,
                SUM(status = 'active' AND (valid_until IS NULL OR valid_until < ?)) AS expired,
                SUM(status = 'left') AS left_count,
                COALESCE(SUM(CASE WHEN status <> 'anonymized' THEN token_balance ELSE 0 END), 0) AS balance
            FROM POS_members WHERE organization_id = ?", [$today, $today, $in30, $today, $org])->fetch();

        // Aantal geldige leden op het einde van elk van de laatste 12 maanden (benadering: lid sinds en lid tot).
        $months = [];
        $first = (new DateTimeImmutable(substr($today, 0, 7) . '-01'))->modify('-11 months');
        for ($i = 0; $i < 12; $i++) {
            $start = $first->modify("+$i months");
            $end = min($start->modify('last day of this month')->format('Y-m-d'), $today);
            $months[] = ['month' => $start->format('Y-m'), 'members' => (int) $this->db->query(
                "SELECT COUNT(*) FROM POS_members WHERE organization_id = ? AND status <> 'anonymized' AND member_since <= ? AND valid_until >= ?", [$org, $end, $end])->fetchColumn()];
        }

        // Lidgeld per seizoen (zonder terugbetaalde).
        $fees = array_map(static fn (array $r): array => ['season_end' => $r['season_end'], 'count' => (int) $r['n'], 'amount_cents' => (int) $r['amount']],
            $this->db->query('SELECT season_end, COUNT(*) AS n, SUM(amount_cents) AS amount FROM POS_member_fees WHERE organization_id = ? AND refunded_at IS NULL GROUP BY season_end ORDER BY season_end DESC LIMIT 6', [$org])->fetchAll());

        // Omzet aan ledenprijs per maand (verkoop min terugbetalingen), laatste 12 maanden.
        $memberSales = array_map(static fn (array $r): array => ['month' => $r['m'], 'amount_cents' => (int) $r['amount']],
            // Sprint 18 (P4): vertrekt van de tickets van de periode (index per vestiging en dag).
            $this->db->query("SELECT DATE_FORMAT(t.business_date, '%Y-%m') AS m, SUM(CASE WHEN t.ticket_type = 'refund' THEN -tl.total_cents ELSE tl.total_cents END) AS amount
                FROM POS_tickets t
                STRAIGHT_JOIN POS_ticket_lines tl ON tl.organization_id = t.organization_id AND tl.ticket_id = t.id
                STRAIGHT_JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
                WHERE t.organization_id = ? AND t.location_id IN (SELECT id FROM POS_locations WHERE organization_id = ?) AND t.business_date >= ?
                  AND t.ticket_type IN ('sale', 'refund') AND ol.price_source = 'member'
                GROUP BY m ORDER BY m", [$org, $org, $first->format('Y-m-d')])->fetchAll());

        $tokenValue = $this->db->query('SELECT MIN(token_value_cents) FROM POS_locations WHERE organization_id = ? AND token_value_cents IS NOT NULL', [$org])->fetchColumn();
        $balance = (int) $c['balance'];

        return [
            'counts' => ['valid' => (int) $c['valid'], 'expiring' => (int) $c['expiring'], 'expired' => (int) $c['expired'], 'left' => (int) $c['left_count']],
            'months' => $months,
            'fees' => $fees,
            'member_sales' => $memberSales,
            'balance' => ['tokens' => $balance, 'value_cents' => $tokenValue !== null && $tokenValue !== false ? $balance * (int) $tokenValue : null],
        ];
    }
}
