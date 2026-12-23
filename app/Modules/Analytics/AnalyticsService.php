<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Core\Clock\ClockInterface;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\ValidationException;
use App\Modules\Orders\BusinessDay;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Organization\OrganizationSettings;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Rapporten over een periode van bedrijfsdagen (I1): overzicht met vergelijking (I3), producten,
 * tijd, personeel, betalingen en btw; dagboek en detailexport voor de boekhouding (I6).
 * Verkoop telt positief, terugbetaling negatief; pro forma telt niet (I2).
 */
final class AnalyticsService
{
    /** I9: hoogstens 13 maanden per opvraging (shared hosting, 4 PHP-processen). */
    public const MAX_DAYS = 400;

    public function __construct(
        private Database $db,
        private OrganizationRepository $organizations,
        private OrganizationSettings $settings,
        private DailySales $daily,
        private ClockInterface $clock,
    ) {
    }

    /** @return array{0: string, 1: string} geldige periode (Y-m-d, Y-m-d) */
    public static function period(?string $from, ?string $to): array
    {
        $re = '/^\d{4}-\d{2}-\d{2}$/';
        if ($from === null || $to === null || !preg_match($re, $from) || !preg_match($re, $to)) {
            throw ValidationException::field('from', 'Kies een periode (van–tot).');
        }
        $a = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $b = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if ($a === false || $b === false || $a->format('Y-m-d') !== $from || $b->format('Y-m-d') !== $to) {
            throw ValidationException::field('from', 'Ongeldige datum.');
        }
        if ($b < $a) {
            throw ValidationException::field('to', '"Tot" ligt vóór "van".');
        }
        if ($a->diff($b)->days >= self::MAX_DAYS) {
            throw ValidationException::field('to', 'Kies hoogstens 13 maanden tegelijk.');
        }

        return [$from, $to];
    }

    /** Vorige periode van dezelfde lengte (I3). @return array{0: string, 1: string} */
    public static function previous(string $from, string $to): array
    {
        $a = new DateTimeImmutable($from);
        $days = $a->diff(new DateTimeImmutable($to))->days + 1;

        return [$a->modify("-$days days")->format('Y-m-d'), $a->modify('-1 day')->format('Y-m-d')];
    }

    // ---------------------------------------------------------------- overzicht

    /** @return array<string, mixed> */
    public function overview(int $org, int $loc, string $from, string $to): array
    {
        $cur = $this->summary($org, $loc, $from, $to);
        [$pf, $pt] = self::previous($from, $to);

        return ['from' => $from, 'to' => $to, 'previous' => ['from' => $pf, 'to' => $pt] + $this->summary($org, $loc, $pf, $pt)] + $cur;
    }

    /** @return array<string, int> */
    private function summary(int $org, int $loc, string $from, string $to): array
    {
        // Sprint 19 (D): afgesloten dagen uit de dagtabel, de rest uit de tickets (DailySales).
        $t = $this->daily->totals($org, $loc, $from, $to);
        $s = ['sale_count' => $t['sale_count'], 'gross_cents' => $t['gross_cents'], 'discount_cents' => $t['discount_cents'], 'sales_cents' => $t['sales_cents'],
            'refund_count' => $t['refund_count'], 'refunds_cents' => $t['refunds_cents'], 'rounding_cents' => $t['rounding_cents'], 'tips_cents' => $t['tips_cents']];
        // Sprint 9 (B1): de verkoop van drankkaarten is voorverkoop, geen omzet.
        $prepaid = $t['prepaid_cents'];
        // Sprint 23: waarborgen zijn ook geen omzet.
        $deposit = $t['deposit_cents'];
        $s['net_cents'] = $s['sales_cents'] - $s['refunds_cents'] - $prepaid - $deposit;
        if ($prepaid !== 0) {
            $s['prepaid_cents'] = $prepaid;
        }
        if ($deposit !== 0) {
            $s['deposit_cents'] = $deposit;
        }
        $s['average_cents'] = $s['sale_count'] > 0 ? intdiv($s['sales_cents'] + intdiv($s['sale_count'], 2), $s['sale_count']) : 0;
        $s['void_count'] = $t['void_count'];
        $s['voids_cents'] = $t['voids_cents'];

        return $s;
    }

    /**
     * Sprint 19: kerncijfers voor Start: vandaag (bedrijfsdag van nu), dezelfde dag vorige week,
     * open bestellingen en de omzet van de laatste 7 dagen.
     *
     * @return array<string, mixed>
     */
    public function dashboard(int $org, int $loc): array
    {
        $l = $this->location($org, $loc);
        $today = BusinessDay::for($this->clock->now(), (string) $l['timezone'], (string) $l['business_day_starts_at']);
        $d = new DateTimeImmutable($today);
        $weekAgo = $d->modify('-7 days')->format('Y-m-d');
        $days = $this->perDay($org, $loc, $d->modify('-6 days')->format('Y-m-d'), $today);
        $now = $this->summary($org, $loc, $today, $today);
        $before = $this->summary($org, $loc, $weekAgo, $weekAgo);
        $open = $this->db->query(
            "SELECT COUNT(*) n, COUNT(DISTINCT table_id) t FROM POS_orders WHERE organization_id = ? AND location_id = ? AND status = 'open'",
            [$org, $loc],
        )->fetch();
        $closed = $this->db->query('SELECT 1 FROM POS_z_reports WHERE organization_id = ? AND location_id = ? AND business_date = ? LIMIT 1', [$org, $loc, $today])->fetchColumn() !== false;

        return [
            'business_date' => $today,
            'day_closed' => $closed,
            'today' => ['net_cents' => $now['net_cents'], 'sale_count' => $now['sale_count'], 'average_cents' => $now['average_cents'], 'tips_cents' => $now['tips_cents']],
            'week_ago' => ['date' => $weekAgo, 'net_cents' => $before['net_cents'], 'sale_count' => $before['sale_count']],
            'open_orders' => (int) $open['n'],
            'open_tables' => (int) $open['t'],
            'days' => $days,
        ];
    }

    /**
     * Sprint 19: omzet per bedrijfsdag (voor de grafiek op Start).
     *
     * @return list<array{date: string, net_cents: int, sale_count: int}>
     */
    public function perDay(int $org, int $loc, string $from, string $to): array
    {
        $days = $this->daily->days($org, $loc, $from, $to);
        $out = [];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $v = $days[$d->format('Y-m-d')] ?? null;
            $out[] = ['date' => $d->format('Y-m-d'), 'net_cents' => $v === null ? 0 : $v['sales_cents'] - $v['refunds_cents'] - $v['prepaid_cents'] - $v['deposit_cents'], 'sale_count' => $v['sale_count'] ?? 0];
        }

        return $out;
    }

    /**
     * Sprint 18: bij een korte periode (tot ± 3 maanden) vertrekt MariaDB anders van de categorieën en
     * leest het alle bestelregels van elk product (1 maand: 376 → 42 ms). Bij een jaar is dat plan wel
     * goed, dan geen hint.
     */
    private static function variantHint(string $from, string $to): string
    {
        $days = (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days;

        return $days <= 92 ? 'FORCE INDEX (PRIMARY)' : '';
    }

    // ---------------------------------------------------------------- producten

    /** @return array<string, mixed> per product (met varianten) en per categorie */
    public function products(int $org, int $loc, string $from, string $to): array
    {
        // Sprint 19 (D): afgesloten dagen uit de dagtabel, de dagen erna uit de tickets.
        $boundary = $this->daily->refresh($org, $loc);
        $sums = [];
        $add = static function (array &$sums, int $pid, ?string $variant, int $qty, int $total): void {
            $k = $pid . "\0" . ($variant ?? "\1");
            $sums[$k] ??= ['product_id' => $pid, 'variant_name' => $variant, 'qty' => 0, 'total' => 0];
            $sums[$k]['qty'] += $qty;
            $sums[$k]['total'] += $total;
        };
        if ($boundary !== null && $from <= $boundary) {
            foreach ($this->daily->productRows($org, $loc, $from, min($to, $boundary)) as $r) {
                $add($sums, $r['product_id'], $r['variant_name'], $r['qty'], $r['total']);
            }
        }
        $liveFrom = $boundary !== null && $boundary >= $from ? (new DateTimeImmutable($boundary))->modify('+1 day')->format('Y-m-d') : $from;
        if ($liveFrom <= $to) {
            foreach ($this->db->query(
                "SELECT v.product_id, l.variant_name,
                        SUM(IF(t.ticket_type = 'refund', -l.quantity, l.quantity)) AS qty,
                        SUM(IF(t.ticket_type = 'refund', -l.total_cents, l.total_cents)) AS total
                   FROM POS_ticket_lines l
                   JOIN POS_tickets t ON t.organization_id = l.organization_id AND t.id = l.ticket_id
                   JOIN POS_order_lines ol ON ol.organization_id = l.organization_id AND ol.id = l.order_line_id
                   JOIN POS_product_variants v " . self::variantHint($liveFrom, $to) . " ON v.organization_id = ol.organization_id AND v.id = ol.variant_id
                  WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
                  GROUP BY v.product_id, l.variant_name",
                [$org, $loc, $liveFrom, $to],
            )->fetchAll() as $r) {
                $add($sums, (int) $r['product_id'], $r['variant_name'], (int) $r['qty'], (int) $r['total']);
            }
        }
        $names = [];
        if ($sums !== []) {
            $ids = array_values(array_unique(array_column($sums, 'product_id')));
            foreach ($this->db->query(
                'SELECT p.id, p.name, c.id AS category_id, c.name AS category FROM POS_products p
                   JOIN POS_categories c ON c.organization_id = p.organization_id AND c.id = p.category_id
                  WHERE p.organization_id = ? AND p.id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
                array_merge([$org], $ids),
            )->fetchAll() as $p) {
                $names[(int) $p['id']] = $p;
            }
        }
        $rows = [];
        foreach ($sums as $x) {
            $p = $names[$x['product_id']] ?? null;
            if ($p !== null) {
                $rows[] = ['product_id' => $x['product_id'], 'product' => $p['name'], 'category_id' => $p['category_id'], 'category' => $p['category'],
                    'variant_name' => $x['variant_name'], 'qty' => $x['qty'], 'total' => $x['total']];
            }
        }
        $products = [];
        $categories = [];
        $total = 0;
        foreach ($rows as $r) {
            $pid = (int) $r['product_id'];
            $products[$pid] ??= ['product_id' => $pid, 'product' => $r['product'], 'category' => $r['category'], 'quantity' => 0, 'total_cents' => 0, 'variants' => []];
            $products[$pid]['quantity'] += (int) $r['qty'];
            $products[$pid]['total_cents'] += (int) $r['total'];
            $products[$pid]['variants'][] = ['variant' => $r['variant_name'], 'quantity' => (int) $r['qty'], 'total_cents' => (int) $r['total']];
            $cid = (int) $r['category_id'];
            $categories[$cid] ??= ['category_id' => $cid, 'category' => $r['category'], 'quantity' => 0, 'total_cents' => 0];
            $categories[$cid]['quantity'] += (int) $r['qty'];
            $categories[$cid]['total_cents'] += (int) $r['total'];
            $total += (int) $r['total'];
        }
        $share = static fn (array $x): array => $x + ['share' => $total > 0 ? round($x['total_cents'] * 100 / $total, 1) : 0.0];
        $products = array_map($share, array_values($products));
        usort($products, static fn (array $a, array $b): int => $b['total_cents'] <=> $a['total_cents'] ?: strcmp($a['product'], $b['product']));
        $categories = array_map($share, array_values($categories));
        usort($categories, static fn (array $a, array $b): int => $b['total_cents'] <=> $a['total_cents']);

        return ['from' => $from, 'to' => $to, 'total_cents' => $total, 'products' => $products, 'categories' => $categories];
    }

    // ---------------------------------------------------------------- tijd

    /** @return array<string, mixed> omzet en tickets per uur (lokale tijd) en per weekdag (1 = maandag) */
    public function time(int $org, int $loc, string $from, string $to): array
    {
        $tz = new DateTimeZone($this->location($org, $loc)['timezone']);
        $hours = array_fill(0, 24, ['tickets' => 0, 'total_cents' => 0]);
        $days = array_fill(1, 7, ['tickets' => 0, 'total_cents' => 0, 'days' => 0]);
        $stmt = $this->db->query(
            "SELECT issued_at, business_date, ticket_type, total_cents FROM POS_tickets
              WHERE organization_id = ? AND location_id = ? AND business_date BETWEEN ? AND ? AND ticket_type IN ('sale', 'refund')",
            [$org, $loc, $from, $to],
        );
        $seenDays = [];
        while (($r = $stmt->fetch()) !== false) {
            $sign = $r['ticket_type'] === 'refund' ? -1 : 1;
            $local = (new DateTimeImmutable($r['issued_at'], new DateTimeZone('UTC')))->setTimezone($tz);
            $h = (int) $local->format('G');
            $d = (int) (new DateTimeImmutable($r['business_date']))->format('N');
            $count = $sign > 0 ? 1 : 0;
            $hours[$h]['tickets'] += $count;
            $hours[$h]['total_cents'] += $sign * (int) $r['total_cents'];
            $days[$d]['tickets'] += $count;
            $days[$d]['total_cents'] += $sign * (int) $r['total_cents'];
            $seenDays[$r['business_date']] = $d;
        }
        foreach ($seenDays as $d) {
            $days[$d]['days']++;
        }

        return [
            'from' => $from, 'to' => $to,
            'hours' => array_map(static fn (int $h, array $x): array => ['hour' => $h] + $x, array_keys($hours), $hours),
            'weekdays' => array_values(array_map(static fn (int $d, array $x): array => ['weekday' => $d] + $x, array_keys($days), $days)),
        ];
    }

    // ---------------------------------------------------------------- personeel

    /** @return array<string, mixed> */
    // Sprint 18: STRAIGHT_JOIN naar de gebruikers: MariaDB begon anders soms bij de (weinige)
    // gebruikers en las alle tickets of bestellingen van de vestiging.
    public function staff(int $org, int $loc, string $from, string $to): array
    {
        $people = [];
        $row = static function (array &$people, int $id, string $name): void {
            $people[$id] ??= ['user_id' => $id, 'name' => $name, 'tickets' => 0, 'sales_cents' => 0, 'tips_cents' => 0, 'discount_cents' => 0,
                'refund_count' => 0, 'refunds_cents' => 0, 'void_count' => 0, 'voids_cents' => 0, 'orders_opened' => 0];
        };
        foreach ($this->db->query(
            "SELECT t.issued_by_user_id uid, u.display_name, t.ticket_type, COUNT(*) n, SUM(t.total_cents) tot, SUM(t.tip_cents) tip, SUM(t.discount_cents) d
               FROM POS_tickets t STRAIGHT_JOIN POS_users u ON u.organization_id = t.organization_id AND u.id = t.issued_by_user_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
              GROUP BY t.issued_by_user_id, u.display_name, t.ticket_type",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $row($people, (int) $r['uid'], $r['display_name']);
            $p = &$people[(int) $r['uid']];
            if ($r['ticket_type'] === 'sale') {
                $p['tickets'] = (int) $r['n'];
                $p['sales_cents'] = (int) $r['tot'];
                $p['tips_cents'] = (int) $r['tip'];
                $p['discount_cents'] = (int) $r['d'];
            } else {
                $p['refund_count'] = (int) $r['n'];
                $p['refunds_cents'] = (int) $r['tot'];
            }
            unset($p);
        }
        foreach ($this->db->query(
            'SELECT l.voided_by_user_id uid, u.display_name, COUNT(*) n, SUM((l.unit_price_cents + l.modifiers_price_cents) * l.quantity) a
               FROM POS_order_lines l JOIN POS_orders o ON o.organization_id = l.organization_id AND o.id = l.order_id
               JOIN POS_users u ON u.organization_id = l.organization_id AND u.id = l.voided_by_user_id
              WHERE l.organization_id = ? AND o.location_id = ? AND o.business_date BETWEEN ? AND ? AND l.voided_at IS NOT NULL
              GROUP BY l.voided_by_user_id, u.display_name',
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $row($people, (int) $r['uid'], $r['display_name']);
            $people[(int) $r['uid']]['void_count'] = (int) $r['n'];
            $people[(int) $r['uid']]['voids_cents'] = (int) $r['a'];
        }
        foreach ($this->db->query(
            'SELECT o.opened_by_user_id uid, u.display_name, COUNT(*) n FROM POS_orders o STRAIGHT_JOIN POS_users u ON u.organization_id = o.organization_id AND u.id = o.opened_by_user_id
              WHERE o.organization_id = ? AND o.location_id = ? AND o.business_date BETWEEN ? AND ? GROUP BY o.opened_by_user_id, u.display_name',
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $row($people, (int) $r['uid'], $r['display_name']);
            $people[(int) $r['uid']]['orders_opened'] = (int) $r['n'];
        }
        $people = array_values($people);
        usort($people, static fn (array $a, array $b): int => $b['sales_cents'] <=> $a['sales_cents'] ?: strcmp($a['name'], $b['name']));

        return ['from' => $from, 'to' => $to, 'staff' => $people];
    }

    // ---------------------------------------------------------------- betalingen

    /** @return array<string, mixed> per betaalwijze; kaart opgesplitst in terminal en manueel */
    /** Netto verkoop van drankkaarten (voorverkoop) in de periode, in eurocent. */
    public function prepaid(int $org, int $loc, string $from, string $to): int
    {
        return (int) $this->db->query(
            "SELECT COALESCE(SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)), 0)
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_prepaid = 1",
            [$org, $loc, $from, $to],
        )->fetchColumn();
    }

    public function payments(int $org, int $loc, string $from, string $to): array
    {
        $methods = [];
        foreach ($this->db->query(
            "SELECT IF(p.method = 'card', IF(p.terminal_payment_id IS NULL, 'card_manual', 'card_terminal'), p.method) m, t.ticket_type,
                    COUNT(*) n, SUM(p.amount_cents) a, SUM(p.tip_cents) tip
               FROM POS_ticket_payments p JOIN POS_tickets t ON t.organization_id = p.organization_id AND t.id = p.ticket_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
              GROUP BY m, t.ticket_type",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $methods[$r['m']] ??= ['method' => $r['m'], 'count' => 0, 'amount_cents' => 0, 'tips_cents' => 0, 'refunds_cents' => 0];
            if ($r['ticket_type'] === 'sale') {
                $methods[$r['m']]['count'] += (int) $r['n'];
                $methods[$r['m']]['amount_cents'] += (int) $r['a'];
                $methods[$r['m']]['tips_cents'] += (int) $r['tip'];
            } else {
                $methods[$r['m']]['refunds_cents'] += (int) $r['a'];
            }
        }
        ksort($methods);
        [$fromUtc, $toUtc] = $this->utcBounds($org, $loc, $from, $to);
        $unattached = $this->db->query(
            "SELECT COUNT(*) n, COALESCE(SUM(amount_cents + tip_cents), 0) a FROM POS_terminal_payments
              WHERE organization_id = ? AND location_id = ? AND status = 'succeeded' AND ticket_id IS NULL AND resolved_at IS NULL AND created_at BETWEEN ? AND ?",
            [$org, $loc, $fromUtc, $toUtc],
        )->fetch();

        return ['from' => $from, 'to' => $to, 'methods' => array_values($methods),
            'terminal_unattached' => ['count' => (int) $unattached['n'], 'amount_cents' => (int) $unattached['a']]];
    }

    // ---------------------------------------------------------------- btw

    /** @return array<string, mixed> */
    public function vat(int $org, int $loc, string $from, string $to): array
    {
        $vat = [];
        foreach ($this->db->query(
            "SELECT t.ticket_type, v.tax_label, v.tax_rate_basis_points r, SUM(v.total_cents) tot, SUM(v.net_cents) net, SUM(v.vat_cents) vat
               FROM POS_ticket_vat v JOIN POS_tickets t ON t.organization_id = v.organization_id AND t.id = v.ticket_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
              GROUP BY t.ticket_type, v.tax_label, v.tax_rate_basis_points",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $sign = $r['ticket_type'] === 'refund' ? -1 : 1;
            $k = $r['tax_label'] . '|' . $r['r'];
            $vat[$k] ??= ['tax_label' => $r['tax_label'], 'tax_rate_basis_points' => (int) $r['r'], 'total_cents' => 0, 'net_cents' => 0, 'vat_cents' => 0];
            $vat[$k]['total_cents'] += $sign * (int) $r['tot'];
            $vat[$k]['net_cents'] += $sign * (int) $r['net'];
            $vat[$k]['vat_cents'] += $sign * (int) $r['vat'];
        }
        ksort($vat, SORT_STRING);

        return ['from' => $from, 'to' => $to, 'rates' => array_values($vat)];
    }

    // ---------------------------------------------------------------- boekhouding

    /** Dagboek (I6): één regel per bedrijfsdag. @return array<string, mixed> */
    public function daybook(int $org, int $loc, string $from, string $to): array
    {
        $days = [];
        $labels = [];
        $methods = [];
        $day = static function (array &$days, string $d): void {
            $days[$d] ??= ['business_date' => $d, 'z_number' => null, 'sales_cents' => 0, 'refunds_cents' => 0, 'net_cents' => 0, 'rounding_cents' => 0, 'tips_cents' => 0,
                'tickets' => 0, 'vat' => [], 'payments' => []];
        };
        foreach ($this->db->query(
            "SELECT business_date, ticket_type, COUNT(*) n, SUM(total_cents) t, SUM(rounding_cents) r, SUM(tip_cents) tip FROM POS_tickets
              WHERE organization_id = ? AND location_id = ? AND business_date BETWEEN ? AND ? AND ticket_type IN ('sale', 'refund') GROUP BY business_date, ticket_type",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $day($days, $r['business_date']);
            $d = &$days[$r['business_date']];
            if ($r['ticket_type'] === 'sale') {
                $d['sales_cents'] = (int) $r['t'];
                $d['tickets'] = (int) $r['n'];
                $d['rounding_cents'] += (int) $r['r'];
                $d['tips_cents'] = (int) $r['tip'];
            } else {
                $d['refunds_cents'] = (int) $r['t'];
                $d['rounding_cents'] -= (int) $r['r'];
            }
            $d['net_cents'] = $d['sales_cents'] - $d['refunds_cents'];
            unset($d);
        }
        foreach ($this->db->query(
            "SELECT t.business_date, t.ticket_type, v.tax_label, v.tax_rate_basis_points r, SUM(v.net_cents) net, SUM(v.vat_cents) vat, SUM(v.total_cents) tot
               FROM POS_ticket_vat v JOIN POS_tickets t ON t.organization_id = v.organization_id AND t.id = v.ticket_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
              GROUP BY t.business_date, t.ticket_type, v.tax_label, v.tax_rate_basis_points",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $day($days, $r['business_date']);
            $sign = $r['ticket_type'] === 'refund' ? -1 : 1;
            $k = $r['tax_label'] . ' ' . rtrim(rtrim(number_format((int) $r['r'] / 100, 2, ',', ''), '0'), ',') . '%';
            $labels[$k] = true;
            $days[$r['business_date']]['vat'][$k] ??= ['net_cents' => 0, 'vat_cents' => 0, 'total_cents' => 0];
            $days[$r['business_date']]['vat'][$k]['net_cents'] += $sign * (int) $r['net'];
            $days[$r['business_date']]['vat'][$k]['vat_cents'] += $sign * (int) $r['vat'];
            $days[$r['business_date']]['vat'][$k]['total_cents'] += $sign * (int) $r['tot'];
        }
        foreach ($this->db->query(
            "SELECT t.business_date, t.ticket_type, p.method, SUM(p.amount_cents) a
               FROM POS_ticket_payments p JOIN POS_tickets t ON t.organization_id = p.organization_id AND t.id = p.ticket_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
              GROUP BY t.business_date, t.ticket_type, p.method",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $day($days, $r['business_date']);
            $methods[$r['method']] = true;
            $days[$r['business_date']]['payments'][$r['method']] = ($days[$r['business_date']]['payments'][$r['method']] ?? 0) + ($r['ticket_type'] === 'refund' ? -1 : 1) * (int) $r['a'];
        }
        foreach ($this->db->query('SELECT business_date, number FROM POS_z_reports WHERE organization_id = ? AND location_id = ? AND business_date BETWEEN ? AND ?', [$org, $loc, $from, $to])->fetchAll() as $r) {
            $day($days, $r['business_date']);
            $days[$r['business_date']]['z_number'] = (int) $r['number'];
        }
        $exempt = $this->settings->isExempt($org);
        $categories = [];
        if ($exempt) {
            // Niet btw-plichtig (L3): omzet per (hoofd)categorie in plaats van per btw-label.
            foreach ($this->db->query(
                "SELECT t.business_date, COALESCE(pc.name, c.name) AS category,
                        SUM(IF(t.ticket_type = 'refund', -l.total_cents, l.total_cents)) AS total
                   FROM POS_ticket_lines l
                   JOIN POS_tickets t ON t.organization_id = l.organization_id AND t.id = l.ticket_id
                   JOIN POS_order_lines ol ON ol.organization_id = l.organization_id AND ol.id = l.order_line_id
                   JOIN POS_product_variants v " . self::variantHint($from, $to) . " ON v.organization_id = ol.organization_id AND v.id = ol.variant_id
                   JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
                   JOIN POS_categories c ON c.organization_id = p.organization_id AND c.id = p.category_id
                   LEFT JOIN POS_categories pc ON pc.organization_id = c.organization_id AND pc.id = c.parent_id
                  WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_prepaid = 0 AND ol.is_deposit = 0
                  GROUP BY t.business_date, COALESCE(pc.name, c.name)",
                [$org, $loc, $from, $to],
            )->fetchAll() as $r) {
                $day($days, $r['business_date']);
                $categories[$r['category']] = true;
                $days[$r['business_date']]['categories'][$r['category']] = (int) $r['total'];
            }
            $categories = array_keys($categories);
            sort($categories);
        }
        // Sprint 9 (B1): voorverkoop van drankkaarten (geen omzet) en betalingen met vakjes (geen ontvangst).
        $club = false;
        foreach ($this->db->query(
            "SELECT t.business_date, SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)) AS p
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_prepaid = 1
              GROUP BY t.business_date",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $day($days, $r['business_date']);
            $days[$r['business_date']]['prepaid_cents'] = (int) $r['p'];
            $club = true;
        }
        foreach ($days as $d) {
            $club = $club || isset($d['payments']['tokens']);
        }
        // Sprint 23: waarborgen (geen omzet): aparte kolom, uit de netto omzet.
        $deposits = false;
        foreach ($this->db->query(
            "SELECT t.business_date, SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)) AS p
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_deposit = 1
              GROUP BY t.business_date",
            [$org, $loc, $from, $to],
        )->fetchAll() as $r) {
            $day($days, $r['business_date']);
            $days[$r['business_date']]['deposit_cents'] = (int) $r['p'];
            $days[$r['business_date']]['net_cents'] -= (int) $r['p'];
            $deposits = true;
        }
        if ($deposits) {
            foreach ($days as $k => $d) {
                $days[$k]['deposit_cents'] ??= 0;
            }
        }
        if ($club) {
            foreach ($days as $k => $d) {
                $days[$k]['prepaid_cents'] ??= 0;
                $days[$k]['tokens_cents'] = $d['payments']['tokens'] ?? 0;
                unset($days[$k]['payments']['tokens']);
                $days[$k]['net_cents'] = $d['sales_cents'] - $d['refunds_cents'] - $days[$k]['prepaid_cents'] - ($d['deposit_cents'] ?? 0);
            }
        }
        ksort($days);
        $labels = array_keys($labels);
        sort($labels);
        $order = ['cash', 'card', 'voucher', 'other'];
        $methods = array_values(array_filter($order, static fn (string $m): bool => isset($methods[$m])));
        $book = ['from' => $from, 'to' => $to, 'vat_labels' => $labels, 'methods' => $methods, 'days' => array_values($days)] + ($club ? ['club' => true] : []) + ($deposits ? ['deposits' => true] : []);

        return $exempt ? ['vat_exempt' => true, 'vat_labels' => [], 'categories' => $categories] + $book : $book;
    }

    public function daybookCsv(array $book): string
    {
        $names = ['cash' => 'Cash', 'card' => 'Kaart', 'voucher' => 'Bon', 'other' => 'Overige'];
        $exempt = !empty($book['vat_exempt']);
        $head = ['Bedrijfsdag', 'Z-nummer', 'Tickets'];
        foreach ($exempt ? [] : $book['vat_labels'] as $l) {
            array_push($head, "Maatstaf $l", "Btw $l");
        }
        foreach ($exempt ? $book['categories'] : [] as $c) {
            $head[] = "Omzet $c";
        }
        array_push($head, $exempt ? 'Verkoop' : 'Verkoop incl. btw', 'Terugbetaald');
        if (!empty($book['club'])) {
            array_push($head, 'Voorverkoop drankkaarten', 'Betaald met drankkaart');
        }
        if (!empty($book['deposits'])) {
            $head[] = 'Waarborgen (geen omzet)';
        }
        $head[] = 'Netto omzet';
        foreach ($book['methods'] as $m) {
            $head[] = 'Ontvangen ' . $names[$m];
        }
        array_push($head, 'Afronding cash', 'Fooien (buiten omzet)');
        $rows = [$head];
        foreach ($book['days'] as $d) {
            $r = [$d['business_date'], $d['z_number'] ?? '', $d['tickets']];
            foreach ($exempt ? [] : $book['vat_labels'] as $l) {
                array_push($r, Csv::eur($d['vat'][$l]['net_cents'] ?? 0), Csv::eur($d['vat'][$l]['vat_cents'] ?? 0));
            }
            foreach ($exempt ? $book['categories'] : [] as $c) {
                $r[] = Csv::eur($d['categories'][$c] ?? 0);
            }
            array_push($r, Csv::eur($d['sales_cents']), Csv::eur(-$d['refunds_cents']));
            if (!empty($book['club'])) {
                array_push($r, Csv::eur($d['prepaid_cents']), Csv::eur($d['tokens_cents']));
            }
            if (!empty($book['deposits'])) {
                $r[] = Csv::eur($d['deposit_cents']);
            }
            $r[] = Csv::eur($d['net_cents']);
            foreach ($book['methods'] as $m) {
                $r[] = Csv::eur($d['payments'][$m] ?? 0);
            }
            array_push($r, Csv::eur($d['rounding_cents']), Csv::eur($d['tips_cents']));
            $rows[] = $r;
        }

        return Csv::build($rows);
    }

    /** Detailexport: één regel per ticketregel, met ticketgegevens. */
    public function detailCsv(int $org, int $loc, string $from, string $to): string
    {
        $exempt = $this->settings->isExempt($org);
        $rows = [array_merge(['Bedrijfsdag', 'Tijd', 'Type', 'Ticket', 'Medewerker', 'Product', 'Variant', 'Extra\'s', 'Aantal', 'Bruto', 'Korting', 'Totaal'],
            $exempt ? [] : ['Btw-label', 'Btw %'], ['Betaalwijzen'])];
        $tz = new DateTimeZone($this->location($org, $loc)['timezone']);
        $stmt = $this->db->query(
            "SELECT t.business_date, t.issued_at, t.ticket_type, t.number, u.display_name, l.product_name, l.variant_name, l.modifiers_text, l.quantity,
                    l.gross_cents, l.discount_cents, l.total_cents, l.tax_label, l.tax_rate_basis_points,
                    (SELECT GROUP_CONCAT(DISTINCT p.method ORDER BY p.method) FROM POS_ticket_payments p WHERE p.organization_id = t.organization_id AND p.ticket_id = t.id) methods
               FROM POS_ticket_lines l JOIN POS_tickets t ON t.organization_id = l.organization_id AND t.id = l.ticket_id
               JOIN POS_users u ON u.organization_id = t.organization_id AND u.id = t.issued_by_user_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
              ORDER BY t.business_date, t.issued_at, t.id, l.id",
            [$org, $loc, $from, $to],
        );
        while (($r = $stmt->fetch()) !== false) {
            $sign = $r['ticket_type'] === 'refund' ? -1 : 1;
            $rows[] = array_merge([
                $r['business_date'], (new DateTimeImmutable($r['issued_at'], new DateTimeZone('UTC')))->setTimezone($tz)->format('H:i'),
                $r['ticket_type'] === 'refund' ? 'Terugbetaling' : 'Verkoop', $r['number'], $r['display_name'], $r['product_name'], $r['variant_name'] ?? '', $r['modifiers_text'] ?? '',
                $sign * (int) $r['quantity'], Csv::eur($sign * (int) $r['gross_cents']), Csv::eur($sign * (int) $r['discount_cents']), Csv::eur($sign * (int) $r['total_cents']),
            ], $exempt ? [] : [$r['tax_label'], number_format((int) $r['tax_rate_basis_points'] / 100, 2, ',', '')], [(string) $r['methods']]);
        }

        return Csv::build($rows);
    }

    /** CSV van een rapport (zoals op het scherm). */
    public function reportCsv(string $kind, array $data): string
    {
        $methodNames = ['cash' => 'Cash', 'card_terminal' => 'Kaart (terminal)', 'card_manual' => 'Kaart (manueel)', 'voucher' => 'Bon', 'other' => 'Overige'];
        $rows = [['Periode', $data['from'] . ' t/m ' . $data['to']], []];
        switch ($kind) {
            case 'overview':
                $p = $data['previous'];
                $rows[] = ['', 'Deze periode', 'Vorige periode (' . $p['from'] . ' t/m ' . $p['to'] . ')'];
                foreach ([['Tickets', 'sale_count', false], ['Bruto', 'gross_cents', true], ['Kortingen', 'discount_cents', true], ['Verkoop', 'sales_cents', true],
                    ['Terugbetaald', 'refunds_cents', true], ['Netto omzet', 'net_cents', true], ['Gemiddeld ticket', 'average_cents', true], ['Fooien', 'tips_cents', true],
                    ['Afronding cash', 'rounding_cents', true], ['Annuleringen (aantal)', 'void_count', false], ['Annuleringen (bedrag)', 'voids_cents', true]] as [$label, $k, $money]) {
                    $rows[] = [$label, $money ? Csv::eur($data[$k]) : $data[$k], $money ? Csv::eur($p[$k]) : $p[$k]];
                }
                break;
            case 'products':
                $rows[] = ['Product', 'Categorie', 'Variant', 'Aantal', 'Omzet', 'Aandeel %'];
                foreach ($data['products'] as $x) {
                    $rows[] = [$x['product'], $x['category'], '', $x['quantity'], Csv::eur($x['total_cents']), number_format($x['share'], 1, ',', '')];
                    if (count($x['variants']) > 1) {
                        foreach ($x['variants'] as $v) {
                            $rows[] = ['', '', $v['variant'] ?? '(standaard)', $v['quantity'], Csv::eur($v['total_cents']), ''];
                        }
                    }
                }
                $rows[] = [];
                $rows[] = ['Categorie', 'Aantal', 'Omzet', 'Aandeel %'];
                foreach ($data['categories'] as $c) {
                    $rows[] = [$c['category'], $c['quantity'], Csv::eur($c['total_cents']), number_format($c['share'], 1, ',', '')];
                }
                break;
            case 'time':
                $rows[] = ['Uur', 'Tickets', 'Omzet'];
                foreach ($data['hours'] as $h) {
                    $rows[] = [sprintf('%02d:00', $h['hour']), $h['tickets'], Csv::eur($h['total_cents'])];
                }
                $rows[] = [];
                $rows[] = ['Weekdag', 'Dagen', 'Tickets', 'Omzet'];
                $names = [1 => 'maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag', 'zondag'];
                foreach ($data['weekdays'] as $d) {
                    $rows[] = [$names[$d['weekday']], $d['days'], $d['tickets'], Csv::eur($d['total_cents'])];
                }
                break;
            case 'staff':
                $rows[] = ['Medewerker', 'Tafels geopend', 'Tickets', 'Omzet', 'Fooien', 'Kortingen', 'Annuleringen', 'Bedrag geannuleerd', 'Terugbetalingen', 'Bedrag terugbetaald'];
                foreach ($data['staff'] as $s) {
                    $rows[] = [$s['name'], $s['orders_opened'], $s['tickets'], Csv::eur($s['sales_cents']), Csv::eur($s['tips_cents']), Csv::eur($s['discount_cents']),
                        $s['void_count'], Csv::eur($s['voids_cents']), $s['refund_count'], Csv::eur($s['refunds_cents'])];
                }
                break;
            case 'payments':
                $rows[] = ['Betaalwijze', 'Aantal', 'Ontvangen', 'Fooien', 'Terugbetaald'];
                foreach ($data['methods'] as $m) {
                    $rows[] = [$methodNames[$m['method']] ?? $m['method'], $m['count'], Csv::eur($m['amount_cents']), Csv::eur($m['tips_cents']), Csv::eur(-$m['refunds_cents'])];
                }
                $rows[] = [];
                $rows[] = ['Terminalbetalingen zonder ticket', $data['terminal_unattached']['count'], Csv::eur($data['terminal_unattached']['amount_cents'])];
                break;
            case 'vat':
                $rows[] = ['Btw-label', 'Tarief %', 'Maatstaf (excl.)', 'Btw', 'Totaal (incl.)'];
                foreach ($data['rates'] as $v) {
                    $rows[] = [$v['tax_label'], number_format($v['tax_rate_basis_points'] / 100, 2, ',', ''), Csv::eur($v['net_cents']), Csv::eur($v['vat_cents']), Csv::eur($v['total_cents'])];
                }
                break;
            default:
                throw HttpException::notFound();
        }

        return Csv::build($rows);
    }

    // ---------------------------------------------------------------- hulp

    /** @return array<string, mixed> */
    public function location(int $org, int $loc): array
    {
        $l = $this->organizations->findLocation($org, $loc);
        if ($l === null) {
            throw HttpException::notFound();
        }

        return $l;
    }

    /**
     * Begin van de eerste en einde van de laatste bedrijfsdag, in UTC (voor tabellen zonder
     * bedrijfsdag, zoals gebeurtenissen en terminalbetalingen).
     *
     * @return array{0: string, 1: string}
     */
    public function utcBounds(int $org, int $loc, string $from, string $to): array
    {
        $l = $this->location($org, $loc);
        $tz = new DateTimeZone($l['timezone']);
        $start = (string) ($l['business_day_starts_at'] ?? '05:00:00');
        $a = new DateTimeImmutable($from . ' ' . $start, $tz);
        $b = (new DateTimeImmutable($to . ' ' . $start, $tz))->modify('+1 day')->modify('-1 second');
        $utc = new DateTimeZone('UTC');

        return [$a->setTimezone($utc)->format('Y-m-d H:i:s'), $b->setTimezone($utc)->format('Y-m-d H:i:s.999')];
    }
}
