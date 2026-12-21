<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

use App\Core\Database\Database;
use App\Core\Http\ValidationException;
use App\Modules\Club\ClubRepository;
use App\Modules\Club\EventService;
use App\Modules\Deposits\DepositService;
use App\Modules\Deposits\SupplierEmptiesService;
use DateTimeImmutable;

/**
 * Sprint 24: jaaroverzicht voor de penningmeester van een vereniging.
 *
 * Alles wat door de kassa en het kasboek ging in één boekjaar: ontvangsten per categorie en
 * per rubriek van het minimumschema voor kleine vzw's, uitgaven, evenementen, maanden,
 * betaalwijzen en wat op het einde van het boekjaar nog openstaat. Bankverrichtingen buiten
 * de kassa staan er niet in (keuze van de gebruiker): het overzicht is te laten nakijken door
 * de boekhouder.
 */
final class AnnualReportService
{
    /** Rubrieken van het minimumschema (staat van ontvangsten en uitgaven). */
    public const INCOME = ['membership' => 'Lidgelden', 'donations' => 'Schenkingen en legaten', 'subsidies' => 'Subsidies', 'other_income' => 'Andere ontvangsten'];
    public const EXPENSES = ['goods' => 'Goederen en diensten', 'salaries' => 'Bezoldigingen', 'other_expenses' => 'Andere uitgaven'];

    private const METHODS = ['cash' => 'Cash', 'card' => 'Kaart', 'voucher' => 'Bon', 'other' => 'Overige', 'tokens' => 'Drankkaart (vakjes)'];

    public function __construct(
        private Database $db,
        private AnalyticsService $analytics,
        private ClubRepository $club,
        private EventService $events,
        private DepositService $deposits,
        private SupplierEmptiesService $empties,
    ) {
    }

    // ---------------------------------------------------------------- boekjaar

    public function startMonth(int $org): int
    {
        return (int) ($this->db->query('SELECT fiscal_year_start_month FROM POS_organizations WHERE id = ?', [$org])->fetchColumn() ?: 1);
    }

    /**
     * Begin en einde van boekjaar $year (het jaar waarin het begint).
     *
     * @return array{0: string, 1: string, 2: string} van, tot, label (bv. "2026" of "2026-2027")
     */
    public static function bounds(int $year, int $startMonth): array
    {
        if ($year < 2000 || $year > 2100) {
            throw ValidationException::field('year', 'Ongeldig boekjaar.');
        }
        $from = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $startMonth));
        $to = $from->modify('+1 year')->modify('-1 day');

        return [$from->format('Y-m-d'), $to->format('Y-m-d'), $startMonth === 1 ? (string) $year : $year . '-' . ($year + 1)];
    }

    // ---------------------------------------------------------------- rubrieken

    /** @return array<string, mixed> instellingen: beginmaand en de rubriek per categorie */
    public function settings(int $org): array
    {
        $cats = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => $r['parent'] !== null ? $r['parent'] . ' › ' . $r['name'] : $r['name'],
            'heading' => $r['annual_heading'], 'default' => 'other_income', 'archived' => $r['archived_at'] !== null,
        ], $this->db->query(
            'SELECT c.id, c.name, p.name AS parent, c.annual_heading, c.archived_at FROM POS_categories c
               LEFT JOIN POS_categories p ON p.organization_id = c.organization_id AND p.id = c.parent_id
              WHERE c.organization_id = ? ORDER BY COALESCE(p.sort_order, c.sort_order), COALESCE(p.name, c.name), c.parent_id IS NOT NULL, c.sort_order, c.name',
            [$org],
        )->fetchAll());
        $cash = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'name' => $r['name'], 'direction' => $r['direction'], 'heading' => $r['annual_heading'],
            'default' => $r['direction'] === 'in' ? 'other_income' : 'goods', 'active' => (bool) $r['is_active'],
        ], $this->db->query('SELECT id, name, direction, annual_heading, is_active FROM POS_cash_categories WHERE organization_id = ? ORDER BY sort_order, name', [$org])->fetchAll());

        return ['fiscal_year_start_month' => $this->startMonth($org), 'categories' => $cats, 'cash_categories' => $cash,
            'headings' => ['income' => self::INCOME, 'expenses' => self::EXPENSES]];
    }

    /**
     * @param array<string, mixed> $data fiscal_year_start_month?, categories?[{id, heading}], cash_categories?[{id, heading}]
     */
    public function saveSettings(int $org, array $data, bool $canOrganization, bool $canHeadings): void
    {
        $errors = [];
        $month = $data['fiscal_year_start_month'] ?? null;
        if ($month !== null && (!$canOrganization || !is_int($month) || $month < 1 || $month > 12)) {
            $errors['fiscal_year_start_month'] = $canOrganization ? 'Kies een maand (1 tot 12).' : 'Alleen de eigenaar kan het boekjaar wijzigen.';
        }
        $updates = [];
        foreach (['categories' => ['POS_categories', array_keys(self::INCOME)], 'cash_categories' => ['POS_cash_categories', array_keys(self::INCOME + self::EXPENSES)]] as $key => [$table, $allowed]) {
            if (!isset($data[$key])) {
                continue;
            }
            if (!$canHeadings) {
                $errors[$key] = 'Je hebt geen recht om de rubrieken te wijzigen.';
                continue;
            }
            if (!is_array($data[$key]) || count($data[$key]) > 500) {
                $errors[$key] = 'Ongeldige lijst.';
                continue;
            }
            foreach ($data[$key] as $i => $row) {
                $id = is_array($row) ? ($row['id'] ?? null) : null;
                $heading = is_array($row) ? ($row['heading'] ?? null) : null;
                if (!is_int($id) || ($heading !== null && !in_array($heading, $allowed, true))) {
                    $errors["$key.$i"] = 'Ongeldige rubriek.';
                    continue;
                }
                $updates[] = [$table, $heading, $id];
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->db->transaction(function () use ($org, $month, $updates): void {
            if ($month !== null) {
                $this->db->query('UPDATE POS_organizations SET fiscal_year_start_month = ? WHERE id = ?', [$month, $org]);
            }
            foreach ($updates as [$table, $heading, $id]) {
                // Alleen rijen van deze organisatie: een id van een andere zaak wijzigt niets.
                $this->db->query("UPDATE $table SET annual_heading = ? WHERE organization_id = ? AND id = ?", [$heading, $org, $id]);
            }
        });
    }

    // ---------------------------------------------------------------- overzicht

    /**
     * @param list<int> $locationIds vestigingen waar de gebruiker rapporten mag zien
     * @return array<string, mixed>
     */
    public function report(int $org, array $locationIds, int $year): array
    {
        $month = $this->startMonth($org);
        [$from, $to, $label] = self::bounds($year, $month);
        $current = $this->year($org, $locationIds, $from, $to, true);
        [$pFrom, $pTo, $pLabel] = self::bounds($year - 1, $month);
        $previous = $this->year($org, $locationIds, $pFrom, $pTo, false);

        return [
            'year' => $year, 'label' => $label, 'from' => $from, 'to' => $to, 'fiscal_year_start_month' => $month,
            'locations' => $this->locationNames($org, $locationIds),
            'previous' => ['label' => $pLabel, 'from' => $pFrom, 'to' => $pTo] + $previous['summary'],
        ] + $current;
    }

    /** @return array<string, mixed> */
    private function year(int $org, array $locs, string $from, string $to, bool $full): array
    {
        $in = implode(',', array_fill(0, max(1, count($locs)), '?'));
        $locs = $locs === [] ? [0] : $locs;

        // Verkoop per categorie (en lidgelden apart), per maand. Voorverkoop en waarborgen zijn geen omzet.
        $byCategory = [];
        $months = [];
        foreach ($this->db->query(
            "SELECT DATE_FORMAT(t.business_date, '%Y-%m') AS ym, c.id AS cat_id, COALESCE(pc.name, c.name) AS cat_name, c.name AS sub_name, pc.id AS parent_id,
                    c.annual_heading AS heading, pc.annual_heading AS parent_heading, p.is_membership, ol.is_prepaid, ol.is_deposit,
                    SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)) AS total
               FROM POS_ticket_lines tl
               JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
               JOIN POS_product_variants v ON v.organization_id = ol.organization_id AND v.id = ol.variant_id
               JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
               JOIN POS_categories c ON c.organization_id = p.organization_id AND c.id = p.category_id
               LEFT JOIN POS_categories pc ON pc.organization_id = c.organization_id AND pc.id = c.parent_id
              WHERE t.organization_id = ? AND t.location_id IN ($in) AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
              GROUP BY ym, c.id, cat_name, sub_name, pc.id, c.annual_heading, pc.annual_heading, p.is_membership, ol.is_prepaid, ol.is_deposit",
            array_merge([$org], $locs, [$from, $to]),
        )->fetchAll() as $r) {
            $total = (int) $r['total'];
            $kind = (int) $r['is_prepaid'] === 1 ? 'prepaid' : ((int) $r['is_deposit'] === 1 ? 'deposit' : 'sales');
            $months[$r['ym']][$kind] = ($months[$r['ym']][$kind] ?? 0) + $total;
            if ($kind !== 'sales') {
                continue;
            }
            $heading = (int) $r['is_membership'] === 1 ? 'membership' : ($r['heading'] ?? $r['parent_heading'] ?? 'other_income');
            $key = $r['cat_name'] . '|' . $heading;
            $byCategory[$key] ??= ['category' => $r['cat_name'], 'heading' => $heading, 'membership' => (int) $r['is_membership'] === 1, 'total_cents' => 0];
            $byCategory[$key]['total_cents'] += $total;
        }
        $sales = array_values(array_filter($byCategory, static fn (array $c): bool => $c['total_cents'] !== 0));
        usort($sales, static fn (array $a, array $b): int => [$a['heading'] === 'membership', -$a['total_cents']] <=> [$b['heading'] === 'membership', -$b['total_cents']]);

        // Tickets: afronding, fooien, betaalwijzen.
        $ticket = $this->db->query(
            "SELECT COALESCE(SUM(IF(ticket_type = 'refund', -rounding_cents, rounding_cents)), 0) r, COALESCE(SUM(IF(ticket_type = 'sale', tip_cents, 0)), 0) tip,
                    COALESCE(SUM(ticket_type = 'sale'), 0) n
               FROM POS_tickets WHERE organization_id = ? AND location_id IN ($in) AND business_date BETWEEN ? AND ? AND ticket_type IN ('sale', 'refund')",
            array_merge([$org], $locs, [$from, $to]),
        )->fetch();
        $payments = [];
        foreach ($this->db->query(
            "SELECT p.method, SUM(IF(t.ticket_type = 'refund', -p.amount_cents, p.amount_cents)) a, SUM(IF(t.ticket_type = 'sale', 1, 0)) n
               FROM POS_ticket_payments p JOIN POS_tickets t ON t.organization_id = p.organization_id AND t.id = p.ticket_id
              WHERE t.organization_id = ? AND t.location_id IN ($in) AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund')
              GROUP BY p.method",
            array_merge([$org], $locs, [$from, $to]),
        )->fetchAll() as $r) {
            $payments[$r['method']] = ['method' => $r['method'], 'label' => self::METHODS[$r['method']] ?? $r['method'], 'count' => (int) $r['n'], 'amount_cents' => (int) $r['a']];
        }
        $payments = array_values(array_intersect_key(array_replace(array_fill_keys(array_keys(self::METHODS), null), $payments), $payments));
        $tokensPaid = 0;
        foreach ($payments as $p) {
            $tokensPaid += $p['method'] === 'tokens' ? $p['amount_cents'] : 0;
        }
        $prepaid = array_sum(array_column($months, 'prepaid'));

        // Kasboek (in en uit de lade, met categorie), in de lokale tijd van elke vestiging.
        $cash = [];
        foreach ($locs as $loc) {
            if ($loc === 0) {
                continue;
            }
            [$fromUtc, $toUtc] = $this->analytics->utcBounds($org, $loc, $from, $to);
            foreach ($this->db->query(
                "SELECT m.type, c.id AS cat_id, c.name, c.annual_heading, SUM(m.amount_cents) a, COUNT(*) n
                   FROM POS_cash_movements m
                   JOIN POS_cash_sessions s ON s.organization_id = m.organization_id AND s.id = m.cash_session_id
                   LEFT JOIN POS_cash_categories c ON c.organization_id = m.organization_id AND c.id = m.category_id
                  WHERE m.organization_id = ? AND s.location_id = ? AND m.type IN ('paid_in', 'paid_out') AND m.created_at BETWEEN ? AND ?
                  GROUP BY m.type, c.id, c.name, c.annual_heading",
                [$org, $loc, $fromUtc, $toUtc],
            )->fetchAll() as $r) {
                $isIn = $r['type'] === 'paid_in';
                $heading = $r['annual_heading'] ?? ($isIn ? 'other_income' : 'goods');
                if ($isIn !== isset(self::INCOME[$heading])) {
                    $heading = $isIn ? 'other_income' : 'other_expenses'; // rubriek past niet bij de richting
                }
                $k = $r['type'] . '|' . ($r['cat_id'] ?? 0) . '|' . $heading;
                $cash[$k] ??= ['direction' => $isIn ? 'in' : 'out', 'category' => $r['name'] ?? 'Zonder categorie', 'heading' => $heading, 'count' => 0, 'amount_cents' => 0];
                $cash[$k]['amount_cents'] += abs((int) $r['a']);
                $cash[$k]['count'] += (int) $r['n'];
            }
        }
        $cashIn = array_values(array_filter($cash, static fn (array $c): bool => $c['direction'] === 'in'));
        $cashOut = array_values(array_filter($cash, static fn (array $c): bool => $c['direction'] === 'out'));

        // Evenementen die in het boekjaar begonnen (resultaat zoals het evenementrapport).
        $events = [];
        $invoiceCosts = 0;
        foreach ($this->db->query(
            "SELECT id, location_id FROM POS_events WHERE organization_id = ? AND location_id IN ($in) AND starts_on BETWEEN ? AND ? ORDER BY starts_on, id",
            array_merge([$org], $locs, [$from, $to]),
        )->fetchAll() as $e) {
            $r = $this->events->report($org, (int) $e['location_id'], (int) $e['id']);
            $invoices = array_sum(array_map(static fn (array $c): int => $c['source'] === 'factuur' ? (int) $c['amount_cents'] : 0, $r['costs']));
            $invoiceCosts += $invoices;
            $events[] = ['name' => $r['event']['name'], 'starts_on' => $r['event']['starts_on'], 'ends_on' => $r['event']['ends_on'], 'tickets' => $r['tickets'],
                'revenue_cents' => $r['revenue_cents'] + (int) ($r['deposit_income_cents'] ?? 0), 'costs_cents' => $r['costs_cents'], 'invoice_costs_cents' => $invoices,
                'result_cents' => $r['result_cents']];
        }

        // Waarborgen: afgeboekt = inkomsten.
        $dep = $this->deposits->periodTotals($org, $locs, $from, $to);

        // Staat van ontvangsten en uitgaven.
        $income = array_fill_keys(array_keys(self::INCOME), []);
        foreach ($sales as $s) {
            $income[$s['heading']][] = ['label' => ($s['membership'] ? 'Lidgelden via de kassa' : 'Verkoop ' . $s['category']), 'amount_cents' => $s['total_cents']];
        }
        foreach ($cashIn as $c) {
            $income[$c['heading']][] = ['label' => 'Kasboek: ' . $c['category'], 'amount_cents' => $c['amount_cents']];
        }
        if ($prepaid - $tokensPaid !== 0) {
            $income['other_income'][] = ['label' => 'Drankkaarten: verkocht min verbruikt (voorverkoop)', 'amount_cents' => $prepaid - $tokensPaid];
        }
        if ($dep['written_off_cents'] !== 0) {
            $income['other_income'][] = ['label' => 'Waarborgen niet teruggebracht (afgeboekt)', 'amount_cents' => $dep['written_off_cents']];
        }
        if ((int) $ticket['r'] !== 0) {
            $income['other_income'][] = ['label' => 'Afronding cash', 'amount_cents' => (int) $ticket['r']];
        }
        $expenses = array_fill_keys(array_keys(self::EXPENSES), []);
        foreach ($cashOut as $c) {
            $expenses[$c['heading']][] = ['label' => 'Kasboek: ' . $c['category'], 'amount_cents' => $c['amount_cents']];
        }
        if ($invoiceCosts !== 0) {
            $expenses['goods'][] = ['label' => 'Kosten ingegeven bij evenementen (facturen)', 'amount_cents' => $invoiceCosts];
        }
        $statement = ['income' => [], 'expenses' => []];
        foreach (['income' => [$income, self::INCOME], 'expenses' => [$expenses, self::EXPENSES]] as $side => [$rows, $names]) {
            foreach ($names as $code => $name) {
                $statement[$side][] = ['heading' => $code, 'name' => $name, 'lines' => $rows[$code], 'total_cents' => array_sum(array_column($rows[$code], 'amount_cents'))];
            }
        }
        $totalIncome = array_sum(array_column($statement['income'], 'total_cents'));
        $totalExpenses = array_sum(array_column($statement['expenses'], 'total_cents'));
        $summary = ['income_cents' => $totalIncome, 'expenses_cents' => $totalExpenses, 'result_cents' => $totalIncome - $totalExpenses,
            'sales_cents' => array_sum(array_column($sales, 'total_cents')), 'tickets' => (int) $ticket['n']];
        if (!$full) {
            return ['summary' => $summary];
        }

        $monthRows = [];
        for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 month')) {
            $ym = $d->format('Y-m');
            $monthRows[] = ['month' => $ym, 'sales_cents' => $months[$ym]['sales'] ?? 0, 'prepaid_cents' => $months[$ym]['prepaid'] ?? 0, 'deposit_cents' => $months[$ym]['deposit'] ?? 0];
        }

        return [
            'summary' => $summary,
            'statement' => $statement,
            'sales' => $sales,
            'cash_in' => $cashIn,
            'cash_out' => $cashOut,
            'events' => $events,
            'months' => $monthRows,
            'payments' => $payments,
            'other' => ['tips_cents' => (int) $ticket['tip'], 'prepaid_cents' => $prepaid, 'tokens_paid_cents' => $tokensPaid, 'deposits' => $dep],
            'open_at_end' => $this->openAt($org, $locs, $to, $from),
        ];
    }

    /** Wat op het einde van het boekjaar nog openstaat (schulden aan gasten/leden, tegoeden). @return array<string, mixed> */
    private function openAt(int $org, array $locs, string $to, string $from): array
    {
        $in = implode(',', array_fill(0, count($locs), '?'));
        // Drankkaarten (papier en digitaal): alles ooit verkocht min alles ooit met vakjes betaald.
        $sold = (int) $this->db->query(
            "SELECT COALESCE(SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)), 0)
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.location_id IN ($in) AND t.business_date <= ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_prepaid = 1",
            array_merge([$org], $locs, [$to]),
        )->fetchColumn();
        $used = (int) $this->db->query(
            "SELECT COALESCE(SUM(IF(t.ticket_type = 'refund', -p.amount_cents, p.amount_cents)), 0)
               FROM POS_ticket_payments p JOIN POS_tickets t ON t.organization_id = p.organization_id AND t.id = p.ticket_id
              WHERE t.organization_id = ? AND t.location_id IN ($in) AND t.business_date <= ? AND t.ticket_type IN ('sale', 'refund') AND p.method = 'tokens'",
            array_merge([$org], $locs, [$to]),
        )->fetchColumn();
        // Digitale vakjes van leden op de einddatum (organisatiebreed).
        $endUtc = $locs[0] !== 0 ? $this->analytics->utcBounds($org, $locs[0], $to, $to)[1] : $to . ' 23:59:59';
        $memberTokens = (int) $this->db->query('SELECT COALESCE(SUM(tokens), 0) FROM POS_member_token_movements WHERE organization_id = ? AND created_at <= ?', [$org, $endUtc])->fetchColumn();
        $tokenValue = $locs[0] !== 0 ? $this->club->tokenValue($org, $locs[0]) : null;
        $deposits = $this->deposits->periodTotals($org, $locs, '1970-01-01', $to);
        $differences = 0;
        foreach ($locs as $loc) {
            if ($loc === 0) {
                continue;
            }
            [$fromUtc, $toUtc] = $this->analytics->utcBounds($org, $loc, $from, $to);
            $differences += (int) $this->db->query(
                "SELECT COALESCE(SUM(counted_cents - expected_cents), 0) FROM POS_cash_sessions
                  WHERE organization_id = ? AND location_id = ? AND closed_at BETWEEN ? AND ? AND counted_cents IS NOT NULL AND expected_cents IS NOT NULL",
                [$org, $loc, $fromUtc, $toUtc],
            )->fetchColumn();
        }

        return [
            'tokens_outstanding_cents' => $sold - $used,
            'member_tokens' => $memberTokens,
            'member_tokens_cents' => $tokenValue !== null ? $memberTokens * $tokenValue : null,
            'deposits_outstanding_cents' => $deposits['issued_cents'] - $deposits['returned_cents'] - $deposits['written_off_cents'],
            'supplier_empties_cents' => $this->empties->balanceOn($org, $locs, $to),
            'cash_differences_cents' => $differences,
        ];
    }

    /** @return list<array{id: int, name: string}> */
    private function locationNames(int $org, array $locs): array
    {
        if ($locs === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($locs), '?'));

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name']],
            $this->db->query("SELECT id, name FROM POS_locations WHERE organization_id = ? AND id IN ($in) ORDER BY name", array_merge([$org], $locs))->fetchAll());
    }

    // ---------------------------------------------------------------- export

    /** @return list<array{0: string, 1: list<list<string|int>>}> tabbladen: naam en rijen (bedragen in eurocent als int) */
    public function sheets(array $r): array
    {
        $sheets = [];
        $s = [['Jaaroverzicht ' . $r['label'], ''], ['Periode', $r['from'] . ' tot ' . $r['to']], ['Vestigingen', implode(', ', array_column($r['locations'], 'name'))], ['', ''],
            ['', 'Boekjaar ' . $r['label'], 'Vorig boekjaar ' . $r['previous']['label']],
            ['Ontvangsten', $r['summary']['income_cents'], $r['previous']['income_cents']],
            ['Uitgaven', $r['summary']['expenses_cents'], $r['previous']['expenses_cents']],
            ['Resultaat', $r['summary']['result_cents'], $r['previous']['result_cents']],
            ['Verkoop (omzet kassa)', $r['summary']['sales_cents'], $r['previous']['sales_cents']],
            ['Tickets', (string) $r['summary']['tickets'], (string) $r['previous']['tickets']], ['', ''],
            ['Alleen wat door de kassa en het kasboek ging. Te laten nakijken door de boekhouder.', '']];
        $sheets[] = ['Samenvatting', $s];
        $st = [['Rubriek', 'Omschrijving', 'Bedrag']];
        foreach (['income' => 'ONTVANGSTEN', 'expenses' => 'UITGAVEN'] as $side => $title) {
            $st[] = [$title, '', ''];
            foreach ($r['statement'][$side] as $h) {
                foreach ($h['lines'] as $l) {
                    $st[] = [$h['name'], $l['label'], $l['amount_cents']];
                }
                $st[] = ['Totaal ' . $h['name'], '', $h['total_cents']];
            }
        }
        $st[] = ['Resultaat', '', $r['summary']['result_cents']];
        $sheets[] = ['Minimumschema', $st];
        $sheets[] = ['Verkoop', array_merge([['Categorie', 'Rubriek', 'Bedrag']],
            array_map(static fn (array $x): array => [$x['category'], (self::INCOME[$x['heading']] ?? $x['heading']), $x['total_cents']], $r['sales']))];
        $sheets[] = ['Kasboek', array_merge([['Richting', 'Categorie', 'Rubriek', 'Aantal', 'Bedrag']],
            array_map(static fn (array $x): array => [$x['direction'] === 'in' ? 'in' : 'uit', $x['category'], (self::INCOME + self::EXPENSES)[$x['heading']], (string) $x['count'], $x['amount_cents']], array_merge($r['cash_in'], $r['cash_out'])))];
        $sheets[] = ['Evenementen', array_merge([['Evenement', 'Van', 'Tot', 'Tickets', 'Opbrengst', 'Kosten', 'Resultaat']],
            array_map(static fn (array $e): array => [$e['name'], $e['starts_on'], $e['ends_on'], (string) $e['tickets'], $e['revenue_cents'], $e['costs_cents'], $e['result_cents']], $r['events']))];
        $sheets[] = ['Per maand', array_merge([['Maand', 'Verkoop', 'Drankkaarten (voorverkoop)', 'Waarborgen']],
            array_map(static fn (array $m): array => [$m['month'], $m['sales_cents'], $m['prepaid_cents'], $m['deposit_cents']], $r['months']))];
        $sheets[] = ['Betaalwijzen', array_merge([['Betaalwijze', 'Tickets', 'Bedrag']],
            array_map(static fn (array $p): array => [$p['label'], (string) $p['count'], $p['amount_cents']], $r['payments']))];
        $o = $r['open_at_end'];
        $sheets[] = ['Open op ' . $r['to'], [['Omschrijving', 'Bedrag'],
            ['Drankkaarten en ledensaldo nog niet verbruikt (schuld)', $o['tokens_outstanding_cents']],
            ['Waarborgen nog bij gasten (schuld)', $o['deposits_outstanding_cents']],
            ['Leeggoed bij leveranciers (tegoed)', $o['supplier_empties_cents']],
            ['Kassaverschillen van het boekjaar', $o['cash_differences_cents']],
            ['Fooien van het boekjaar (niet in de ontvangsten)', $r['other']['tips_cents']]]];

        return $sheets;
    }

    public function csv(array $r): string
    {
        $rows = [];
        foreach ($this->sheets($r) as [$name, $sheet]) {
            $rows[] = ['## ' . $name];
            foreach ($sheet as $row) {
                $rows[] = array_map(static fn (string|int $v): string => is_int($v) ? Csv::eur($v) : $v, $row);
            }
            $rows[] = [''];
        }

        return Csv::build($rows);
    }

    /** Excel-bestand (.xlsx) met een tabblad per onderdeel; bedragen als getallen in euro. Geeft het pad terug. */
    public function xlsx(array $r, string $path): string
    {
        return (new XlsxWriter())->write($path, $this->sheets($r));
    }
}
