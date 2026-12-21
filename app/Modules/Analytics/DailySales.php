<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Core\Database\Database;

/**
 * Sprint 19 (D): dagtabel voor de omzet (audit december 2026, P5).
 *
 * Een bedrijfsdag die met een Z-rapport is afgesloten, verandert niet meer:
 *  - afrekenen en terugbetalen gebeurt altijd op de bedrijfsdag van nu, en dat kan niet meer op
 *    een afgesloten dag (409 day_closed);
 *  - het Z-rapport vraagt dat alle bestellingen van de vestiging dicht zijn, dus ook annuleringen
 *    op een oudere bestelling kunnen niet meer.
 * Daarom bewaren we per vestiging de totalen van elke dag tot en met de laatste Z-dag (de
 * "grens"). Rapporten tellen die dagen uit POS_daily_sales en POS_daily_product_sales op, en
 * rekenen alleen de dagen erna nog uit de tickets.
 *
 * De tabellen vullen zich vanzelf: na een Z-rapport en bij het openen van een rapport. De eerste
 * keer na de update gebeurt dat voor heel de historiek in één keer.
 */
final class DailySales
{
    /** Kolommen van het dagoverzicht (zelfde namen als AnalyticsService::summary). */
    public const FIELDS = ['sale_count', 'gross_cents', 'discount_cents', 'sales_cents', 'refund_count', 'refunds_cents', 'rounding_cents', 'tips_cents', 'prepaid_cents', 'deposit_cents', 'void_count', 'voids_cents'];

    public function __construct(private Database $db)
    {
    }

    /** Laatste bedrijfsdag in de dagtabel (of null), zonder bij te werken. */
    public function boundary(int $org, int $loc): ?string
    {
        $d = $this->db->query('SELECT MAX(business_date) FROM POS_daily_sales WHERE organization_id = ? AND location_id = ?', [$org, $loc])->fetchColumn();

        return $d === null || $d === false ? null : (string) $d;
    }

    /** Hoogstens zoveel dagen per keer bijvullen: de eerste keer na de update gaat het om een jaar of meer. */
    public const CHUNK_DAYS = 31;

    /**
     * Vult de dagtabel aan richting de laatste Z-dag van de vestiging, hoogstens CHUNK_DAYS dagen
     * per oproep (een maand: ± 0,2 s; een jaar in één keer: ± 3 s). Geeft de grens terug: alle
     * dagen tot en met die datum staan in de dagtabel (een dag zonder rij had geen verkoop). De
     * dagen erna rekenen de rapporten uit de tickets, dus het resultaat klopt altijd.
     */
    public function refresh(int $org, int $loc, int $maxDays = self::CHUNK_DAYS): ?string
    {
        $lastZ = $this->db->query('SELECT MAX(business_date) FROM POS_z_reports WHERE organization_id = ? AND location_id = ?', [$org, $loc])->fetchColumn();
        $boundary = $this->boundary($org, $loc);
        if ($lastZ === null || $lastZ === false || ($boundary !== null && $boundary >= (string) $lastZ)) {
            return $boundary;
        }
        $lastZ = (string) $lastZ;

        return $this->db->transaction(function () use ($org, $loc, $lastZ, $maxDays): ?string {
            // Eén tegelijk per vestiging (twee rapporten die tegelijk openen).
            $this->db->query('SELECT id FROM POS_locations WHERE organization_id = ? AND id = ? FOR UPDATE', [$org, $loc]);
            $boundary = $this->boundary($org, $loc);
            if ($boundary !== null && $boundary >= $lastZ) {
                return $boundary;
            }
            if ($boundary === null) {
                // Eerste keer: vanaf de oudste bedrijfsdag met tickets of bestellingen.
                $first = $this->db->query(
                    'SELECT LEAST(COALESCE((SELECT MIN(business_date) FROM POS_tickets WHERE organization_id = ? AND location_id = ?), ?),
                                  COALESCE((SELECT MIN(business_date) FROM POS_orders WHERE organization_id = ? AND location_id = ?), ?))',
                    [$org, $loc, $lastZ, $org, $loc, $lastZ],
                )->fetchColumn();
                $from = min((string) $first, $lastZ);
            } else {
                $from = (new \DateTimeImmutable($boundary))->modify('+1 day')->format('Y-m-d');
            }
            $until = min($lastZ, (new \DateTimeImmutable($from))->modify('+' . (max(1, $maxDays) - 1) . ' days')->format('Y-m-d'));
            $lastZ = $until; // vanaf hier: de grens van deze ronde
            $days = $this->compute($org, $loc, $from, $lastZ);
            $days[$lastZ] ??= array_fill_keys(self::FIELDS, 0); // de grens staat altijd in de tabel
            ksort($days);
            foreach (array_chunk($days, 200, true) as $chunk) {
                $sql = [];
                $args = [];
                foreach ($chunk as $date => $v) {
                    $sql[] = '(?, ?, ?, ' . implode(', ', array_fill(0, count(self::FIELDS), '?')) . ', UTC_TIMESTAMP(3))';
                    array_push($args, $org, $loc, $date);
                    foreach (self::FIELDS as $f) {
                        $args[] = $v[$f];
                    }
                }
                $this->db->query('INSERT INTO POS_daily_sales (organization_id, location_id, business_date, ' . implode(', ', self::FIELDS) . ', computed_at) VALUES ' . implode(', ', $sql), $args);
            }
            $rows = $this->db->query(
                "SELECT t.business_date d, v.product_id p, l.variant_name v,
                        SUM(IF(t.ticket_type = 'refund', -l.quantity, l.quantity)) q,
                        SUM(IF(t.ticket_type = 'refund', -l.total_cents, l.total_cents)) c
                   FROM POS_ticket_lines l
                   JOIN POS_tickets t ON t.organization_id = l.organization_id AND t.id = l.ticket_id
                   JOIN POS_order_lines ol ON ol.organization_id = l.organization_id AND ol.id = l.order_line_id
                   JOIN POS_product_variants v ON v.organization_id = ol.organization_id AND v.id = ol.variant_id
                  WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
                  GROUP BY t.business_date, v.product_id, l.variant_name",
                [$org, $loc, $from, $lastZ],
            )->fetchAll();
            foreach (array_chunk($rows, 300) as $chunk) {
                $args = [];
                foreach ($chunk as $r) {
                    array_push($args, $org, $loc, $r['d'], (int) $r['p'], $r['v'], (int) $r['q'], (int) $r['c']);
                }
                $this->db->query('INSERT INTO POS_daily_product_sales (organization_id, location_id, business_date, product_id, variant_name, quantity, total_cents) VALUES '
                    . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?)')), $args);
            }

            return $lastZ;
        });
    }

    /**
     * Achtergrondtaak (TaskRunner): vestigingen waarvan de dagtabel achterloopt een stuk bijvullen.
     *
     * @return int aantal bijgevulde stukken
     */
    public function catchUp(int $budget = 6): int
    {
        $n = 0;
        $late = $this->db->query(
            "SELECT z.organization_id o, z.location_id l FROM POS_z_reports z
              GROUP BY z.organization_id, z.location_id
             HAVING MAX(z.business_date) > COALESCE((SELECT MAX(d.business_date) FROM POS_daily_sales d WHERE d.organization_id = z.organization_id AND d.location_id = z.location_id), '1000-01-01')
              LIMIT 50",
        )->fetchAll();
        foreach ($late as $r) {
            while ($n < $budget) {
                $before = $this->boundary((int) $r['o'], (int) $r['l']);
                $after = $this->refresh((int) $r['o'], (int) $r['l']);
                if ($after === $before) {
                    break;
                }
                $n++;
            }
        }

        return $n;
    }

    /**
     * Totalen per bedrijfsdag rechtstreeks uit de tickets (ook gebruikt voor de dagen na de grens).
     *
     * @return array<string, array<string, int>> per datum (Y-m-d)
     */
    public function compute(int $org, int $loc, string $from, string $to): array
    {
        $days = [];
        $day = static function (array &$days, string $d): void {
            $days[$d] ??= array_fill_keys(self::FIELDS, 0);
        };
        foreach ($this->db->query(
            "SELECT business_date d, ticket_type, COUNT(*) n, SUM(gross_cents) g, SUM(discount_cents) dc, SUM(total_cents) t, SUM(rounding_cents) r, SUM(tip_cents) tip
               FROM POS_tickets WHERE organization_id = ? AND location_id = ? AND business_date BETWEEN ? AND ? AND ticket_type IN ('sale', 'refund')
              GROUP BY business_date, ticket_type",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $d = (string) $r['d'];
            $day($days, $d);
            if ($r['ticket_type'] === 'sale') {
                $days[$d]['sale_count'] += (int) $r['n'];
                $days[$d]['gross_cents'] += (int) $r['g'];
                $days[$d]['discount_cents'] += (int) $r['dc'];
                $days[$d]['sales_cents'] += (int) $r['t'];
                $days[$d]['rounding_cents'] += (int) $r['r'];
                $days[$d]['tips_cents'] += (int) $r['tip'];
            } else {
                $days[$d]['refund_count'] += (int) $r['n'];
                $days[$d]['refunds_cents'] += (int) $r['t'];
                $days[$d]['rounding_cents'] -= (int) $r['r'];
            }
        }
        foreach ($this->db->query(
            "SELECT t.business_date d, SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)) c
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_prepaid = 1
              GROUP BY t.business_date",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $day($days, (string) $r['d']);
            $days[(string) $r['d']]['prepaid_cents'] += (int) $r['c'];
        }
        // Sprint 23: waarborgen (geen omzet).
        foreach ($this->db->query(
            "SELECT t.business_date d, SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)) c
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_deposit = 1
              GROUP BY t.business_date",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $day($days, (string) $r['d']);
            $days[(string) $r['d']]['deposit_cents'] += (int) $r['c'];
        }
        foreach ($this->db->query(
            'SELECT o.business_date d, COUNT(*) n, COALESCE(SUM((l.unit_price_cents + l.modifiers_price_cents) * l.quantity), 0) a
               FROM POS_order_lines l JOIN POS_orders o ON o.organization_id = l.organization_id AND o.id = l.order_id
              WHERE l.organization_id = ? AND o.location_id = ? AND o.business_date BETWEEN ? AND ? AND l.voided_at IS NOT NULL
              GROUP BY o.business_date',
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $day($days, (string) $r['d']);
            $days[(string) $r['d']]['void_count'] += (int) $r['n'];
            $days[(string) $r['d']]['voids_cents'] += (int) $r['a'];
        }

        return $days;
    }

    /**
     * Totalen per bedrijfsdag voor een periode: afgesloten dagen uit de dagtabel, de rest uit de
     * tickets.
     *
     * @return array<string, array<string, int>> per datum (alleen dagen met gegevens)
     */
    public function days(int $org, int $loc, string $from, string $to): array
    {
        $boundary = $this->refresh($org, $loc);
        $days = [];
        if ($boundary !== null && $from <= $boundary) {
            foreach ($this->db->query(
                'SELECT business_date, ' . implode(', ', self::FIELDS) . ' FROM POS_daily_sales
                  WHERE organization_id = ? AND location_id = ? AND business_date BETWEEN ? AND ?',
                [$org, $loc, $from, min($to, $boundary)],
            )->fetchAll() as $r) {
                $days[(string) $r['business_date']] = array_map('intval', array_intersect_key($r, array_flip(self::FIELDS)));
            }
        }
        $liveFrom = $boundary !== null && $boundary >= $from ? (new \DateTimeImmutable($boundary))->modify('+1 day')->format('Y-m-d') : $from;
        if ($liveFrom <= $to) {
            $days += $this->compute($org, $loc, $liveFrom, $to);
        }
        ksort($days);

        return $days;
    }

    /** @return array<string, int> opgeteld over de periode */
    public function totals(int $org, int $loc, string $from, string $to): array
    {
        $sum = array_fill_keys(self::FIELDS, 0);
        foreach ($this->days($org, $loc, $from, $to) as $v) {
            foreach (self::FIELDS as $f) {
                $sum[$f] += $v[$f];
            }
        }

        return $sum;
    }

    /**
     * Verkoop per product en variant voor afgesloten dagen (tot en met de grens).
     *
     * @return list<array{product_id: int, variant_name: ?string, qty: int, total: int}>
     */
    public function productRows(int $org, int $loc, string $from, string $to): array
    {
        return array_map(static fn (array $r): array => ['product_id' => (int) $r['product_id'], 'variant_name' => $r['variant_name'], 'qty' => (int) $r['qty'], 'total' => (int) $r['total']],
            $this->db->query(
                'SELECT product_id, variant_name, SUM(quantity) qty, SUM(total_cents) total FROM POS_daily_product_sales
                  WHERE organization_id = ? AND location_id = ? AND business_date BETWEEN ? AND ?
                  GROUP BY product_id, variant_name',
                [$org, $loc, $from, $to],
            )->fetchAll());
    }
}
