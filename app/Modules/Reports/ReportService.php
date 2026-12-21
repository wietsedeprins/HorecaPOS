<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Cash\CashRepository;
use App\Modules\Fiscal\FiscalJournal;
use App\Modules\Orders\BusinessDay;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Organization\OrganizationSettings;
use App\Modules\Payments\TicketRepository;

/**
 * X-rapport (tussentijds, verandert niets) en Z-rapport (E11): sluit de bedrijfsdag af per
 * vestiging, doorlopend genummerd, onveranderlijk. Een rapport omvat alle journaalposities sinds
 * het vorige Z-rapport, zodat er nooit een ticket tussen twee rapporten valt.
 */
final class ReportService
{
    public function __construct(
        private Database $db,
        private FiscalJournal $journal,
        private TicketRepository $tickets,
        private CashRepository $cash,
        private OrganizationRepository $organizations,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private OrganizationSettings $settings,
        private \App\Modules\Analytics\DailySales $daily,
    ) {
    }

    /** Sprint 21B: een toestel dat zo lang niets meer liet horen, kan offline zijn. */
    public const SILENT_SECONDS = 180;
    /** ... maar alleen als het de laatste uren nog gebruikt werd (niet: al dagen uit). */
    public const SILENT_WINDOW_SECONDS = 6 * 3600;

    /**
     * Sprint 21B: kassatoestellen van deze vestiging die nog offline verkopen hebben (zelf gemeld)
     * of die de laatste uren gebruikt werden maar al een paar minuten niets meer lieten horen.
     *
     * @return list<array{id: int, name: string, reason: string, pending: int, pending_since: ?string, last_seen_at: ?string}>
     */
    public function offlineDevices(int $org, int $locationId, ?int $exceptDeviceId = null): array
    {
        $now = $this->clock->now();
        $silent = SystemClock::toDb($now->modify('-' . self::SILENT_SECONDS . ' seconds'));
        $window = SystemClock::toDb($now->modify('-' . self::SILENT_WINDOW_SECONDS . ' seconds'));
        $rows = $this->db->query(
            "SELECT id, name, offline_pending, offline_pending_since, last_seen_at FROM POS_devices
              WHERE organization_id = ? AND location_id = ? AND status = 'active' AND type IN ('pos', 'tablet', 'handheld') AND id <> ?
                AND (offline_pending > 0 OR (last_seen_at >= ? AND last_seen_at < ?))
              ORDER BY name, id",
            [$org, $locationId, $exceptDeviceId ?? 0, $window, $silent],
        )->fetchAll();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'reason' => (int) $r['offline_pending'] > 0 ? 'pending' : 'silent',
            'pending' => (int) $r['offline_pending'],
            'pending_since' => $r['offline_pending_since'] !== null ? substr((string) $r['offline_pending_since'], 0, 19) : null,
            'last_seen_at' => $r['last_seen_at'] !== null ? substr((string) $r['last_seen_at'], 0, 19) : null,
        ], $rows);
    }

    /** @return array<string, mixed> */
    public function x(int $org, int $locationId, ?int $exceptDeviceId = null): array
    {
        $fromSeq = $this->lastZSeq($locationId) + 1;
        $toSeq = $this->journal->lastSeq($locationId);

        return [
            'kind' => 'X',
            'business_date' => $this->businessDate($org, $locationId),
            'generated_at' => SystemClock::toDb($this->clock->now()),
            'from_seq' => $fromSeq,
            'to_seq' => $toSeq,
            'open_orders' => (int) $this->db->query("SELECT COUNT(*) FROM POS_orders WHERE organization_id = ? AND location_id = ? AND status = 'open'", [$org, $locationId])->fetchColumn(),
            'open_drawers' => $this->cash->openCountAtLocation($org, $locationId),
            'offline_devices' => $this->offlineDevices($org, $locationId, $exceptDeviceId),
        ] + $this->totals($org, $locationId, $fromSeq, $toSeq);
    }

    /** @return array<string, mixed> het nieuwe Z-rapport */
    public function z(array $device, array $staff, bool $confirmOffline = false): array
    {
        if (!in_array(Permission::REPORTS_CLOSE_DAY, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht om de dag af te sluiten.');
        }
        $org = $device['organization_id'];
        $locationId = $device['location_id'];
        $date = $this->businessDate($org, $locationId);

        // Sprint 21B: waarschuwen (niet weigeren) als een toestel nog offline verkopen kan hebben.
        // Die komen anders op de volgende bedrijfsdag (markering "laat").
        $offline = $this->offlineDevices($org, $locationId, (int) $device['id']);
        if ($offline !== [] && !$confirmOffline) {
            $names = implode(', ', array_map(static fn (array $d): string => $d['name'] . ($d['reason'] === 'pending' ? ' (' . $d['pending'] . ' te versturen)' : ' (niet verbonden)'), $offline));
            throw HttpException::conflict('offline_pending', 'Mogelijk nog verkopen zonder internet op: ' . $names . '. Bevestig om toch af te sluiten; die verkopen komen dan op de volgende dag.');
        }

        $id = $this->db->transaction(function () use ($org, $locationId, $device, $staff, $date): int {
            $position = $this->journal->reserve($org, $locationId);
            if ($this->tickets->zExists($locationId, $date)) {
                throw HttpException::conflict('day_closed', 'Deze bedrijfsdag is al afgesloten.');
            }
            if ($this->cash->openCountAtLocation($org, $locationId) > 0) {
                throw HttpException::conflict('drawers_open', 'Sluit eerst alle kassalades (Lade → Sluiten) op elk toestel.');
            }
            $open = (int) $this->db->query("SELECT COUNT(*) FROM POS_orders WHERE organization_id = ? AND location_id = ? AND status = 'open'", [$org, $locationId])->fetchColumn();
            if ($open > 0) {
                throw HttpException::conflict('orders_open', "Er staan nog $open open bestelling(en). Reken ze af of annuleer ze.");
            }
            $fromSeq = $this->lastZSeq($locationId) + 1;
            $totals = $this->totals($org, $locationId, $fromSeq, $position['seq'] - 1);
            $number = $this->tickets->nextNumber($locationId, 'z');
            $this->db->query(
                'INSERT INTO POS_z_reports (organization_id, location_id, number, business_date, from_seq, to_seq, totals, created_by_user_id, created_by_device_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$org, $locationId, $number, $date, $fromSeq, $position['seq'], FiscalJournal::canonical($totals), $staff['id'], $device['id'], SystemClock::toDb($this->clock->now())],
            );
            $id = (int) $this->db->pdo()->lastInsertId();
            $this->journal->append($position, 'report.z', $id, $this->journalPayload($org, $id));
            $this->audit->record($org, 'report.z', $locationId, $staff['id'], $device['id'], 'z_report', $id, ['number' => $number, 'business_date' => $date]);

            return $id;
        });
        // Sprint 19 (D): de afgesloten dag meteen in de dagtabel. Lukt dat niet, dan gebeurt het
        // vanzelf bij het volgende rapport; het Z-rapport zelf is al bewaard.
        try {
            $this->daily->refresh($org, $locationId);
        } catch (\Throwable) {
        }

        return (array) $this->find($org, $id);
    }

    /** @return array<string, mixed>|null */
    public function find(int $org, int $id): ?array
    {
        $row = $this->db->query(
            'SELECT z.*, u.display_name FROM POS_z_reports z JOIN POS_users u ON u.organization_id = z.organization_id AND u.id = z.created_by_user_id WHERE z.organization_id = ? AND z.id = ?',
            [$org, $id],
        )->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'kind' => 'Z', 'id' => (int) $row['id'], 'location_id' => (int) $row['location_id'], 'number' => (int) $row['number'],
            'business_date' => $row['business_date'], 'generated_at' => $row['created_at'], 'created_by' => $row['display_name'],
            'from_seq' => (int) $row['from_seq'], 'to_seq' => (int) $row['to_seq'],
        ] + json_decode((string) $row['totals'], true, 32, JSON_THROW_ON_ERROR);
    }

    /** Journaalinhoud van een Z-rapport, opgebouwd uit de tabel (ook voor de controle). @return array<string, mixed>|null */
    public function journalPayload(int $org, int $id): ?array
    {
        $row = $this->db->query('SELECT number, business_date, from_seq, to_seq, totals, created_by_user_id, created_at FROM POS_z_reports WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'number' => (int) $row['number'], 'business_date' => $row['business_date'], 'from_seq' => (int) $row['from_seq'], 'to_seq' => (int) $row['to_seq'],
            'user_id' => (int) $row['created_by_user_id'], 'created_at' => $row['created_at'],
            'totals' => json_decode((string) $row['totals'], true, 32, JSON_THROW_ON_ERROR),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function list(int $org, int $locationId): array
    {
        return array_map(static function (array $r): array {
            $t = json_decode((string) $r['totals'], true, 32, JSON_THROW_ON_ERROR);

            return ['id' => (int) $r['id'], 'number' => (int) $r['number'], 'business_date' => $r['business_date'], 'created_at' => $r['created_at'],
                'net_total_cents' => $t['net_total_cents'], 'sale_count' => $t['tickets']['sale']['count']];
        }, $this->db->query('SELECT id, number, business_date, created_at, totals FROM POS_z_reports WHERE organization_id = ? AND location_id = ? ORDER BY number DESC LIMIT 400', [$org, $locationId])->fetchAll());
    }

    /** Z-rapport als CSV (puntkomma, Excel-vriendelijk). */
    public function csv(array $report): string
    {
        $rows = [['Rapport', $report['kind'] . ($report['number'] ?? '')], ['Bedrijfsdag', $report['business_date']], ['Aangemaakt', $report['generated_at']], []];
        $rows[] = ['Omzet', 'Bedrag (EUR)'];
        $rows[] = ['Verkoop bruto', self::eur($report['sales']['gross_cents'])];
        $rows[] = ['Kortingen', self::eur(-$report['sales']['discount_cents'])];
        $rows[] = ['Verkoop', self::eur($report['sales']['total_cents'])];
        $rows[] = ['Terugbetalingen', self::eur(-$report['refunds']['total_cents'])];
        $rows[] = ['Netto omzet', self::eur($report['net_total_cents'])];
        if (!empty($report['prepaid_cents'])) {
            $rows[] = ['Voorverkoop drankkaarten (geen omzet)', self::eur($report['prepaid_cents'])];
        }
        if (!empty($report['deposits'])) {
            $rows[] = ['Waarborgen ontvangen (geen omzet)', self::eur($report['deposits']['received_cents'])];
            $rows[] = ['Waarborgen terug (' . $report['deposits']['returned_count'] . ')', self::eur(-$report['deposits']['returned_cents'])];
            if (!empty($report['deposits']['returned_token_cents'])) {
                $rows[] = ['  waarvan op het saldo van leden (' . $report['deposits']['returned_tokens'] . ' vakjes)', self::eur(-$report['deposits']['returned_token_cents'])];
            }
        }
        $rows[] = ['Afronding cash', self::eur($report['rounding_cents'])];
        $rows[] = ['Fooien (buiten omzet)', self::eur($report['tips_cents'])];
        $rows[] = [];
        if (empty($report['vat_exempt'])) {
            $rows[] = ['Btw-label', 'Tarief %', 'Incl. btw', 'Excl. btw', 'Btw'];
        }
        foreach (empty($report['vat_exempt']) ? $report['vat'] : [] as $v) {
            $rows[] = [$v['tax_label'], number_format($v['tax_rate_basis_points'] / 100, 2, ',', ''), self::eur($v['total_cents']), self::eur($v['net_cents']), self::eur($v['vat_cents'])];
        }
        $rows[] = [];
        $rows[] = ['Betaalwijze', 'Bedrag (EUR)'];
        foreach ($report['payments'] as $p) {
            $rows[] = [$p['method'], self::eur($p['amount_cents'])];
        }
        $rows[] = [];
        $rows[] = ['Tickets', 'Aantal', 'Eerste', 'Laatste'];
        foreach (['sale' => 'Verkoop', 'refund' => 'Terugbetaling', 'proforma' => 'Pro forma'] as $k => $label) {
            $t = $report['tickets'][$k];
            $rows[] = [$label, $t['count'], $t['first'] ?? '', $t['last'] ?? ''];
        }
        $rows[] = ['Annuleringen', $report['voids']['count'], self::eur($report['voids']['amount_cents'])];
        $rows[] = [];
        $rows[] = ['Kassalades', 'Verwacht', 'Geteld', 'Verschil'];
        foreach ($report['drawers'] as $d) {
            $rows[] = ['Lade ' . $d['session_id'], self::eur($d['expected_cents']), self::eur($d['counted_cents']), self::eur($d['difference_cents'])];
        }
        // Sprint 18 (B5): één CSV-opbouw voor het hele programma (formules geneutraliseerd).
        return \App\Modules\Analytics\Csv::build($rows);
    }

    // ---------------------------------------------------------------- intern

    /** @return array<string, mixed> totalen over de journaalposities [from, to] */
    private function totals(int $org, int $locationId, int $fromSeq, int $toSeq): array
    {
        $range = [$org, $locationId, $fromSeq, $toSeq];
        $where = 't.organization_id = ? AND t.location_id = ? AND t.journal_seq BETWEEN ? AND ?';
        $tickets = ['sale' => ['count' => 0, 'first' => null, 'last' => null], 'refund' => ['count' => 0, 'first' => null, 'last' => null], 'proforma' => ['count' => 0, 'first' => null, 'last' => null]];
        $sums = ['sale' => ['gross_cents' => 0, 'discount_cents' => 0, 'total_cents' => 0, 'rounding_cents' => 0, 'tip_cents' => 0], 'refund' => ['gross_cents' => 0, 'discount_cents' => 0, 'total_cents' => 0, 'rounding_cents' => 0, 'tip_cents' => 0]];
        foreach ($this->db->query("SELECT t.ticket_type, COUNT(*) AS n, MIN(t.number) AS first, MAX(t.number) AS last, SUM(t.gross_cents) AS g, SUM(t.discount_cents) AS d,
                                          SUM(t.total_cents) AS tot, SUM(t.rounding_cents) AS r, SUM(t.tip_cents) AS tip
                                     FROM POS_tickets t WHERE $where GROUP BY t.ticket_type", $range)->fetchAll() as $r) {
            $tickets[$r['ticket_type']] = ['count' => (int) $r['n'], 'first' => (int) $r['first'], 'last' => (int) $r['last']];
            if (isset($sums[$r['ticket_type']])) {
                $sums[$r['ticket_type']] = ['gross_cents' => (int) $r['g'], 'discount_cents' => (int) $r['d'], 'total_cents' => (int) $r['tot'], 'rounding_cents' => (int) $r['r'], 'tip_cents' => (int) $r['tip']];
            }
        }
        $vat = [];
        foreach ($this->db->query("SELECT t.ticket_type, v.tax_label, v.tax_rate_basis_points, SUM(v.total_cents) AS tot, SUM(v.net_cents) AS net, SUM(v.vat_cents) AS vat
                                     FROM POS_ticket_vat v JOIN POS_tickets t ON t.organization_id = v.organization_id AND t.id = v.ticket_id
                                    WHERE $where AND t.ticket_type IN ('sale', 'refund') GROUP BY t.ticket_type, v.tax_label, v.tax_rate_basis_points", $range)->fetchAll() as $r) {
            $sign = $r['ticket_type'] === 'refund' ? -1 : 1;
            $key = $r['tax_label'] . '|' . $r['tax_rate_basis_points'];
            $vat[$key] ??= ['tax_label' => $r['tax_label'], 'tax_rate_basis_points' => (int) $r['tax_rate_basis_points'], 'total_cents' => 0, 'net_cents' => 0, 'vat_cents' => 0];
            $vat[$key]['total_cents'] += $sign * (int) $r['tot'];
            $vat[$key]['net_cents'] += $sign * (int) $r['net'];
            $vat[$key]['vat_cents'] += $sign * (int) $r['vat'];
        }
        ksort($vat, SORT_STRING);
        $payments = [];
        foreach ($this->db->query("SELECT t.ticket_type, p.method, SUM(p.amount_cents) AS a, SUM(p.tip_cents) AS tip, COUNT(*) AS n, SUM(p.tokens) AS tk
                                     FROM POS_ticket_payments p JOIN POS_tickets t ON t.organization_id = p.organization_id AND t.id = p.ticket_id
                                    WHERE $where GROUP BY t.ticket_type, p.method", $range)->fetchAll() as $r) {
            $sign = $r['ticket_type'] === 'refund' ? -1 : 1;
            $payments[$r['method']] ??= ['method' => $r['method'], 'amount_cents' => 0, 'tip_cents' => 0, 'count' => 0] + ($r['method'] === 'tokens' ? ['tokens' => 0] : []);
            $payments[$r['method']]['amount_cents'] += $sign * (int) $r['a'];
            $payments[$r['method']]['tip_cents'] += (int) $r['tip'];
            $payments[$r['method']]['count'] += (int) $r['n'];
            if ($r['method'] === 'tokens') {
                $payments['tokens']['tokens'] += $sign * (int) $r['tk'];
            }
        }
        // Sprint 9 (B1): verkoop van drankkaarten is voorverkoop, geen omzet.
        $prepaid = (int) $this->db->query(
            "SELECT COALESCE(SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)), 0)
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE $where AND t.ticket_type IN ('sale', 'refund') AND ol.is_prepaid = 1",
            $range,
        )->fetchColumn();
        // Sprint 23: waarborgen ontvangen (ticketregels) en teruggegeven (journaal), geen omzet.
        $deposit = (int) $this->db->query(
            "SELECT COALESCE(SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)), 0)
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE $where AND t.ticket_type IN ('sale', 'refund') AND ol.is_deposit = 1",
            $range,
        )->fetchColumn();
        $depositReturns = $this->db->query(
            "SELECT COUNT(*) n, COALESCE(SUM(d.amount_cents), 0) a, COALESCE(SUM(d.cash_cents), 0) c, COALESCE(SUM(d.token_cents), 0) tc, COALESCE(SUM(d.tokens), 0) tk
               FROM POS_fiscal_journal j JOIN POS_deposit_returns d ON d.organization_id = j.organization_id AND d.id = j.entity_id
              WHERE j.organization_id = ? AND j.location_id = ? AND j.seq BETWEEN ? AND ? AND j.type = 'deposit.return'",
            $range,
        )->fetch();
        ksort($payments, SORT_STRING);
        $drawers = array_map(static fn (array $r): array => [
            'session_id' => (int) $r['id'], 'device' => $r['device_name'], 'opened_at' => $r['opened_at'], 'closed_at' => $r['closed_at'],
            'opening_float_cents' => (int) $r['opening_float_cents'], 'expected_cents' => (int) $r['expected_cents'],
            'counted_cents' => (int) $r['counted_cents'], 'difference_cents' => (int) $r['difference_cents'],
        ], $this->db->query(
            "SELECT s.id, d.name AS device_name, s.opened_at, s.closed_at, s.opening_float_cents, s.expected_cents, s.counted_cents, s.difference_cents
               FROM POS_fiscal_journal j
               JOIN POS_cash_sessions s ON s.organization_id = j.organization_id AND s.id = j.entity_id
               JOIN POS_devices d ON d.organization_id = s.organization_id AND d.id = s.device_id
              WHERE j.organization_id = ? AND j.location_id = ? AND j.seq BETWEEN ? AND ? AND j.type = 'drawer.closed' ORDER BY j.seq",
            $range,
        )->fetchAll());
        $movements = ['paid_in' => 0, 'paid_out' => 0, 'no_sale' => 0];
        foreach ($this->db->query("SELECT m.type, SUM(m.amount_cents) AS a, COUNT(*) AS n FROM POS_fiscal_journal j
                                     JOIN POS_cash_movements m ON m.organization_id = j.organization_id AND m.id = j.entity_id
                                    WHERE j.organization_id = ? AND j.location_id = ? AND j.seq BETWEEN ? AND ? AND j.type = 'drawer.movement' GROUP BY m.type", $range)->fetchAll() as $r) {
            $movements[$r['type']] = $r['type'] === 'no_sale' ? (int) $r['n'] : (int) $r['a'];
        }
        // Annuleringen van verstuurde regels sinds het vorige Z-rapport (buiten het journaal, ter info).
        $since = $this->db->query('SELECT created_at FROM POS_z_reports WHERE location_id = ? AND to_seq < ? ORDER BY number DESC LIMIT 1', [$locationId, $fromSeq])->fetchColumn();
        $voids = $this->db->query(
            'SELECT COUNT(*) AS n, COALESCE(SUM((l.unit_price_cents + l.modifiers_price_cents) * l.quantity), 0) AS a
               FROM POS_order_lines l JOIN POS_orders o ON o.organization_id = l.organization_id AND o.id = l.order_id
              WHERE l.organization_id = ? AND o.location_id = ? AND l.voided_at IS NOT NULL AND l.voided_at > ?',
            [$org, $locationId, $since !== false ? $since : '1970-01-01 00:00:00'],
        )->fetch();

        // Niet btw-plichtig: momentopname in het rapport (alleen dan een extra sleutel, zodat btw-plichtige rapporten gelijk blijven).
        $exempt = $this->settings->isExempt($org) ? ['vat_exempt' => true] : [];
        if ($prepaid !== 0) {
            $exempt['prepaid_cents'] = $prepaid;
        }
        if ($deposit !== 0 || (int) $depositReturns['n'] > 0) {
            $exempt['deposits'] = [
                'received_cents' => $deposit, 'returned_cents' => (int) $depositReturns['a'], 'returned_count' => (int) $depositReturns['n'],
                'returned_cash_cents' => (int) $depositReturns['c'], 'returned_token_cents' => (int) $depositReturns['tc'], 'returned_tokens' => (int) $depositReturns['tk'],
                'net_cents' => $deposit - (int) $depositReturns['a'],
            ];
            if ((int) $depositReturns['c'] !== 0) {
                $movements['deposit_return'] = -(int) $depositReturns['c'];
            }
        }

        return $exempt + [
            'tickets' => $tickets,
            'sales' => ['gross_cents' => $sums['sale']['gross_cents'], 'discount_cents' => $sums['sale']['discount_cents'], 'total_cents' => $sums['sale']['total_cents']],
            'refunds' => ['total_cents' => $sums['refund']['total_cents']],
            'net_total_cents' => $sums['sale']['total_cents'] - $sums['refund']['total_cents'] - $prepaid - $deposit,
            'rounding_cents' => $sums['sale']['rounding_cents'] - $sums['refund']['rounding_cents'],
            'tips_cents' => $sums['sale']['tip_cents'],
            'vat' => array_values($vat),
            'payments' => array_values($payments),
            'cash_movements' => $movements,
            'drawers' => $drawers,
            'voids' => ['count' => (int) $voids['n'], 'amount_cents' => (int) $voids['a']],
        ];
    }

    private function lastZSeq(int $locationId): int
    {
        return (int) $this->db->query('SELECT COALESCE(MAX(to_seq), 0) FROM POS_z_reports WHERE location_id = ?', [$locationId])->fetchColumn();
    }

    private function businessDate(int $org, int $locationId): string
    {
        $location = $this->organizations->findLocation($org, $locationId);
        if ($location === null) {
            throw HttpException::notFound();
        }

        return BusinessDay::for($this->clock->now(), (string) $location['timezone'], (string) $location['business_day_starts_at']);
    }

    private static function eur(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '');
    }
}
