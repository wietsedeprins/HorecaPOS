<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 8: rapporten (A), boekhoudexport (B), archief (C), voorraad (D) en activiteit (E).
 */
final class AnalyticsApiTest extends ApiTestCase
{
    /** @var array<string, int> */
    private array $ids = [];
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    /** Pils € 3,33 (A 21 %), Steak € 24,00 (B 12 %), Wijn: fles € 24,00 en glas € 5,00 (0,2 fles). */
    private function setUpShop(): void
    {
        $this->o = $this->bootstrapOrganization();
        $this->owner = $this->login('eigenaar@example.test');
        $org = $this->o['org'];
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $drinks = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $food = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Eten'])['data']['id'];
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $drinks, 'production_area_id' => (int) $areas['Bar'], 'name' => 'Pils',
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 333]]]);
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $food, 'production_area_id' => (int) $areas['Keuken'], 'name' => 'Steak',
            'tax_label_eat_in' => 'B', 'tax_label_take_away' => 'C', 'variants' => [['price_cents' => 2400]]]);
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $drinks, 'production_area_id' => (int) $areas['Bar'], 'name' => 'Wijn',
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['name' => 'fles', 'price_cents' => 2400], ['name' => 'glas', 'price_cents' => 500]]]);
        foreach ($this->db->query('SELECT p.name, v.name AS v, v.id, p.id AS pid FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$org])->fetchAll() as $r) {
            $this->ids[strtolower($r['name'] . ($r['v'] ? '-' . $r['v'] : ''))] = (int) $r['id'];
            $this->ids['product:' . $r['name']] = (int) $r['pid'];
        }
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 5]);
        foreach ($this->db->query('SELECT name, id FROM POS_tables WHERE location_id = ?', [$this->o['location']])->fetchAll(\PDO::FETCH_KEY_PAIR) as $n => $id) {
            $this->ids['t' . $n] = (int) $id;
        }
        $this->ids['waiter'] = $this->createUser($org, $this->o['location'], 'waiter', 'Kelner', null, '4826');
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Manager', null, '593712');
    }

    private function device(): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Tablet', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.80');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);

        return $d;
    }

    private function as(TestClient $d, string $who): void
    {
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids[$who], 'pin' => ['waiter' => '4826', 'manager' => '593712'][$who]]);
        self::assertSame(200, $d->status(), "Aanmelden als $who");
    }

    /** @param array<string, int> $items variant => aantal @return array<string, mixed> */
    private function order(TestClient $d, string $table, array $items): array
    {
        $lines = [];
        foreach ($items as $v => $q) {
            $lines[] = ['variant_id' => $this->ids[$v], 'quantity' => $q];
        }
        $o = $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids[$table]], 'lines' => $lines])['data'];
        self::assertSame(201, $d->status());

        return $o;
    }

    /** @return list<array{order_line_id: int, quantity: int}> */
    private function all(array $order): array
    {
        $out = [];
        foreach ($order['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                if ($l['voided_at'] === null) {
                    $out[] = ['order_line_id' => $l['id'], 'quantity' => $l['quantity']];
                }
            }
        }

        return $out;
    }

    private function pay(TestClient $d, array $order, array $payments, array $extra = []): array
    {
        $t = $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $this->all($order), 'payments' => $payments] + $extra)['data'];
        self::assertSame(201, $d->status(), (string) json_encode($t));

        return $t;
    }

    private function q(string $path, string $from, string $to, string $extra = ''): string
    {
        return $path . '?location_id=' . $this->o['location'] . "&from=$from&to=$to" . $extra;
    }

    /**
     * Dag 1 (11/11): Kelner tafel 1 (2 pils + steak = 30,66, cash), Manager tafel 2 (pils, kaart, fooi 1,00, 10 % korting),
     * terugbetaling van 1 pils; annulering van een steak op tafel 3 (daarna geannuleerde bestelling). Z-rapport.
     * Dag 2 (12/11): Kelner tafel 1 (glas wijn ×2 = 10,00, kaart).
     */
    private function twoDays(TestClient $d): array
    {
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $this->as($d, 'waiter');
        $t1 = $this->pay($d, $this->order($d, 't1', ['pils' => 2, 'steak' => 1]), [['method' => 'cash', 'tendered_cents' => 5000]]);
        $this->as($d, 'manager');
        $t2 = $this->pay($d, $this->order($d, 't2', ['pils' => 1]), [['method' => 'card', 'amount_cents' => 300, 'tip_cents' => 100]],
            ['discount' => ['type' => 'percent', 'value' => 10], 'reason' => 'Vaste klant']);
        $line = $t1['lines'][0];
        $d->json('POST', '/api/v1/pos/tickets/' . $t1['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'cash', 'reason' => 'Lauw bier',
            'lines' => [['ticket_line_id' => $line['id'], 'quantity' => 1]]]);
        self::assertSame(201, $d->status());
        $o3 = $this->order($d, 't3', ['steak' => 1]);
        $d->json('POST', '/api/v1/pos/lines/' . $o3['sends'][0]['lines'][0]['id'] . '/void', ['reason' => 'Verkeerd getikt']);
        self::assertSame(200, $d->status());
        $d->json('POST', '/api/v1/pos/orders/' . $o3['uuid'] . '/cancel', ['reason' => 'Klant vertrokken']);
        $expected = $d->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'];
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => $expected, 'counts' => []]);
        self::assertSame(200, $d->status());
        $z = $d->json('POST', '/api/v1/pos/reports/z')['data'];
        self::assertSame(201, $d->status(), (string) json_encode($z));

        $this->clock->advance(86400);
        $d->forgetCsrf(); // sessie verlopen na een dag
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $this->as($d, 'waiter');
        $this->pay($d, $this->order($d, 't1', ['wijn-glas' => 2]), [['method' => 'card', 'amount_cents' => 1000]]);
        $this->owner = $this->login('eigenaar@example.test'); // beheersessie verliep intussen

        return ['z' => $z, 't1' => $t1, 't2' => $t2];
    }

    // ---------------------------------------------------------------- A en B

    public function testReportsMatchZAndSplitByProductStaffPaymentAndVat(): void
    {
        $this->setUpShop();
        $d = $this->device();
        $r = $this->twoDays($d);
        $o = $this->owner;

        // Dag 1 alleen: moet exact aansluiten op het Z-rapport.
        $day1 = $o->json('GET', $this->q('/api/v1/analytics/overview', '2026-11-11', '2026-11-11'))['data'];
        self::assertSame(200, $o->status());
        self::assertSame($r['z']['net_total_cents'], $day1['net_cents'], 'Netto omzet = Z-rapport');
        self::assertSame($r['z']['tips_cents'], $day1['tips_cents']);
        self::assertSame($r['z']['rounding_cents'], $day1['rounding_cents']);
        self::assertSame([2, 3066 + 300, 333], [$day1['sale_count'], $day1['sales_cents'], $day1['refunds_cents']]);
        self::assertSame([1, 2400], [$day1['void_count'], $day1['voids_cents']], 'Steak geannuleerd; de lege bestelling annuleren voegt geen regel toe');

        // Twee dagen, met vergelijking.
        $both = $o->json('GET', $this->q('/api/v1/analytics/overview', '2026-11-11', '2026-11-12'))['data'];
        self::assertSame(3366 + 1000 - 333, $both['net_cents']);
        self::assertSame(['from' => '2026-11-09', 'to' => '2026-11-10'], array_intersect_key($both['previous'], ['from' => 1, 'to' => 1]));
        self::assertSame(0, $both['previous']['net_cents']);

        $products = $o->json('GET', $this->q('/api/v1/analytics/products', '2026-11-11', '2026-11-12'))['data'];
        $byName = array_column($products['products'], null, 'product');
        self::assertSame([2, 666 - 333 + 300], [$byName['Pils']['quantity'], $byName['Pils']['total_cents']], '3 verkocht, 1 terug; korting zit in het totaal');
        self::assertSame([2, 1000], [$byName['Wijn']['quantity'], $byName['Wijn']['total_cents']]);
        self::assertSame($products['total_cents'], array_sum(array_column($products['categories'], 'total_cents')));

        $staff = array_column($o->json('GET', $this->q('/api/v1/analytics/staff', '2026-11-11', '2026-11-12'))['data']['staff'], null, 'name');
        self::assertSame([2, 3066 + 1000, 2], [$staff['Kelner']['tickets'], $staff['Kelner']['sales_cents'], $staff['Kelner']['orders_opened']]);
        self::assertSame([1, 300, 100, 33, 1, 333], [$staff['Manager']['tickets'], $staff['Manager']['sales_cents'], $staff['Manager']['tips_cents'],
            $staff['Manager']['discount_cents'], $staff['Manager']['refund_count'], $staff['Manager']['refunds_cents']]);
        self::assertSame(1, $staff['Manager']['void_count']);

        $pay = array_column($o->json('GET', $this->q('/api/v1/analytics/payments', '2026-11-11', '2026-11-12'))['data']['methods'], null, 'method');
        self::assertSame(['card_manual', 'cash'], array_keys($pay));
        self::assertSame([1300, 100], [$pay['card_manual']['amount_cents'], $pay['card_manual']['tips_cents']]);
        self::assertSame([3065, 335], [$pay['cash']['amount_cents'], $pay['cash']['refunds_cents']], 'Cash afgerond op 5 cent');

        $vat = $o->json('GET', $this->q('/api/v1/analytics/vat', '2026-11-11', '2026-11-12'))['data']['rates'];
        self::assertSame(['A', 'B'], array_column($vat, 'tax_label'));
        self::assertSame(3366 + 1000 - 333, array_sum(array_column($vat, 'total_cents')));
        foreach ($vat as $v) {
            self::assertSame($v['total_cents'], $v['net_cents'] + $v['vat_cents']);
        }

        $time = $o->json('GET', $this->q('/api/v1/analytics/time', '2026-11-11', '2026-11-12'))['data'];
        self::assertSame(3, $time['hours'][13]['tickets'], '12:00 UTC = 13:00 in Brussel');
        self::assertSame([2, 1], [$time['weekdays'][2]['tickets'], $time['weekdays'][3]['tickets']], 'verkooptickets op woensdag 11/11 en donderdag 12/11');
        self::assertSame([3066 + 300 - 333, 1000], [$time['weekdays'][2]['total_cents'], $time['weekdays'][3]['total_cents']], 'terugbetaling telt negatief');

        // Dagboek: één regel per bedrijfsdag, met Z-nummer, btw per label en ontvangsten.
        $book = $o->json('GET', $this->q('/api/v1/accounting/daybook', '2026-11-11', '2026-11-12'))['data'];
        self::assertSame(['2026-11-11', '2026-11-12'], array_column($book['days'], 'business_date'));
        self::assertSame([$r['z']['number'], null], array_column($book['days'], 'z_number'));
        self::assertSame(['A 21%', 'B 12%'], $book['vat_labels']);
        self::assertSame(['cash', 'card'], $book['methods']);
        self::assertSame($r['z']['net_total_cents'], $book['days'][0]['net_cents']);

        $o->json('GET', $this->q('/api/v1/accounting/daybook', '2026-11-11', '2026-11-12', '&format=csv'));
        $csv = $o->last->content();
        self::assertStringStartsWith("\xEF\xBB\xBF" . 'Bedrijfsdag;Z-nummer;Tickets;Maatstaf A 21%;Btw A 21%;Maatstaf B 12%;Btw B 12%', $csv);
        self::assertStringContainsString('text/csv', (string) $o->last->header('content-type'));
        $lines = explode("\r\n", trim(substr($csv, 3)));
        self::assertCount(3, $lines);
        self::assertStringStartsWith('2026-11-12;;1;8,26;1,74;0,00;0,00;10,00;0,00;10,00;0,00;10,00;0,00;0,00', $lines[2]);

        $o->json('GET', $this->q('/api/v1/accounting/detail', '2026-11-11', '2026-11-12'));
        $detail = explode("\r\n", trim(substr($o->last->content(), 3)));
        self::assertCount(1 + 2 + 1 + 1 + 1, $detail, 'Kop + 2 regels t1 + 1 regel t2 + terugbetaling + wijn');
        self::assertStringContainsString(';Terugbetaling;1;Manager;Pils;;;-1;-3,33;0,00;-3,33;A;21,00;cash', $o->last->content());

        foreach (['overview', 'products', 'time', 'staff', 'payments', 'vat'] as $kind) {
            $o->json('GET', $this->q("/api/v1/analytics/$kind", '2026-11-11', '2026-11-12', '&format=csv'));
            self::assertSame(200, $o->status(), $kind);
            self::assertStringStartsWith("\xEF\xBB\xBFPeriode;2026-11-11 t/m 2026-11-12", $o->last->content(), $kind);
        }

        // Periode: te lang, omgekeerd, ongeldig.
        $o->json('GET', $this->q('/api/v1/analytics/overview', '2025-01-01', '2026-11-12'));
        self::assertSame(422, $o->status());
        $o->json('GET', $this->q('/api/v1/analytics/overview', '2026-11-12', '2026-11-11'));
        self::assertSame(422, $o->status());
        $o->json('GET', $this->q('/api/v1/analytics/overview', '2026-02-30', '2026-03-01'));
        self::assertSame(422, $o->status());
    }

    // ---------------------------------------------------------------- E

    // ---------------------------------------------------------------- Sprint 19 (D): dagtabel en Start

    public function testDailyTableIsFilledAfterZAndUsedByReportsAndDashboard(): void
    {
        $this->setUpShop();
        $d = $this->device();
        $r = $this->twoDays($d);
        $o = $this->owner;
        $org = $this->o['org'];
        $loc = $this->o['location'];

        // Na het Z-rapport van 11/11 staat die dag in de dagtabel; 12/11 is nog open en staat er niet in.
        $rows = $this->db->query('SELECT business_date, sale_count, sales_cents, refunds_cents, void_count, voids_cents, tips_cents, prepaid_cents FROM POS_daily_sales WHERE organization_id = ?', [$org])->fetchAll();
        self::assertSame([['business_date' => '2026-11-11', 'sale_count' => 2, 'sales_cents' => 3366, 'refunds_cents' => 333, 'void_count' => 1, 'voids_cents' => 2400, 'tips_cents' => 100, 'prepaid_cents' => 0]],
            array_map(static fn (array $x): array => array_map(static fn ($v) => is_numeric($v) && !str_contains((string) $v, '-') ? (int) $v : $v, $x), $rows));
        $products = $this->db->query('SELECT product_id, variant_name, quantity, total_cents FROM POS_daily_product_sales WHERE organization_id = ? ORDER BY product_id', [$org])->fetchAll();
        self::assertSame([[$this->ids['product:Pils'], 2], [$this->ids['product:Steak'], 1]], array_map(static fn (array $x): array => [(int) $x['product_id'], (int) $x['quantity']], $products), 'Pils: 2 + 1 verkocht, 1 terugbetaald');

        // De dagtabel en de tickets geven hetzelfde: dag 1 uit de tabel, dag 2 uit de tickets.
        $daily = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Analytics\DailySales::class);
        $live = $daily->compute($org, $loc, '2026-11-11', '2026-11-11')['2026-11-11'];
        $stored = $this->db->query('SELECT ' . implode(', ', \App\Modules\Analytics\DailySales::FIELDS) . ' FROM POS_daily_sales WHERE organization_id = ? AND business_date = ?', [$org, '2026-11-11'])->fetch();
        self::assertSame($live, array_map('intval', $stored));
        $both = $o->json('GET', $this->q('/api/v1/analytics/overview', '2026-11-11', '2026-11-12'))['data'];
        self::assertSame(3366 + 1000 - 333, $both['net_cents']);
        $p = array_column($o->json('GET', $this->q('/api/v1/analytics/products', '2026-11-11', '2026-11-12'))['data']['products'], null, 'product');
        self::assertSame([2, 1, 2], [$p['Pils']['quantity'], $p['Steak']['quantity'], $p['Wijn']['quantity']]);

        // Bewijs dat de rapporten de dagtabel lezen voor afgesloten dagen (en niet de tickets).
        $this->db->query('UPDATE POS_daily_sales SET sales_cents = sales_cents + 100000 WHERE organization_id = ?', [$org]);
        $day1 = $o->json('GET', $this->q('/api/v1/analytics/overview', '2026-11-11', '2026-11-11'))['data'];
        self::assertSame($r['z']['net_total_cents'] + 100000, $day1['net_cents']);
        $this->db->query('UPDATE POS_daily_sales SET sales_cents = sales_cents - 100000 WHERE organization_id = ?', [$org]);

        // Leeg maken: het volgende rapport of de achtergrondtaak vult ze opnieuw aan.
        $this->db->query('DELETE FROM POS_daily_product_sales WHERE organization_id = ?', [$org]);
        $this->db->query('DELETE FROM POS_daily_sales WHERE organization_id = ?', [$org]);
        self::assertSame(1, $daily->catchUp());
        self::assertSame('2026-11-11', $daily->boundary($org, $loc));
        self::assertSame(0, $daily->catchUp(), 'Al bij');

        // Start: kerncijfers van de bedrijfsdag van nu (12/11) en de omzet van 7 dagen.
        $dash = $o->json('GET', '/api/v1/analytics/dashboard?location_id=' . $loc)['data'];
        self::assertSame(200, $o->status());
        self::assertSame(['2026-11-12', false, 1000, 1, 1000], [$dash['business_date'], $dash['day_closed'], $dash['today']['net_cents'], $dash['today']['sale_count'], $dash['today']['average_cents']]);
        self::assertSame(['2026-11-05', 0], [$dash['week_ago']['date'], $dash['week_ago']['net_cents']]);
        self::assertSame(0, $dash['open_orders']);
        self::assertCount(7, $dash['days']);
        self::assertSame(['2026-11-11', 3366 - 333], [$dash['days'][5]['date'], $dash['days'][5]['net_cents']]);
        self::assertSame(['2026-11-12', 1000], [$dash['days'][6]['date'], $dash['days'][6]['net_cents']]);

        // Zonder rapportenrecht of zonder aanmelding: geen kerncijfers.
        $anon = $this->client('192.0.2.82');
        $anon->json('GET', '/api/v1/analytics/dashboard?location_id=' . $loc);
        self::assertSame(401, $anon->status());
        $other = $this->bootstrapOrganization('Andere vereniging', 'andere@example.test');
        $o->json('GET', '/api/v1/analytics/dashboard?location_id=' . $other['location']);
        self::assertSame(403, $o->status(), 'Vestiging van een andere organisatie');
    }

    public function testActivityShowsWhoDidWhatAndWhoServedWhichTable(): void
    {
        $this->setUpShop();
        $d = $this->device();
        $this->twoDays($d);
        $o = $this->owner;

        $all = $o->json('GET', $this->q('/api/v1/activity', '2026-11-11', '2026-11-11'))['data']['items'];
        $whats = array_map(static fn (array $i): string => $i['who'] . ': ' . $i['what'], $all);
        self::assertContains('Kelner: Geopend (bestelling #1)', $whats);
        self::assertContains('Manager: Regel geannuleerd: 1 × Steak — "Verkeerd getikt"', $whats, 'Zelf goedgekeurd: geen "goedgekeurd door"');
        self::assertContains('Manager: Bestelling geannuleerd — "Klant vertrokken"', $whats);
        self::assertContains('Manager: Terugbetaling van ticket #1: € -3,33 (cash) — "Lauw bier"', $whats);
        self::assertContains('Manager: Korting € 0,33 — "Vaste klant"', $whats);
        self::assertContains('Manager: Dag afgesloten (Z-rapport #1)', $whats);
        self::assertSame($all, array_values(array_filter($all, static fn (array $i): bool => true)), 'Nieuwste eerst');
        for ($i = 1; $i < count($all); $i++) {
            self::assertGreaterThanOrEqual($all[$i]['at'], $all[$i - 1]['at']);
        }

        $kelner = $o->json('GET', $this->q('/api/v1/activity', '2026-11-11', '2026-11-12', '&user_id=' . $this->ids['waiter']))['data']['items'];
        self::assertNotEmpty($kelner);
        self::assertSame(['Kelner'], array_values(array_unique(array_column($kelner, 'who'))));
        $table1 = $o->json('GET', $this->q('/api/v1/activity', '2026-11-11', '2026-11-12', '&table=1'))['data']['items'];
        self::assertSame(['Tafel 1'], array_values(array_unique(array_column($table1, 'where'))));
        $voids = $o->json('GET', $this->q('/api/v1/activity', '2026-11-11', '2026-11-12', '&group=voids'))['data']['items'];
        self::assertCount(2, $voids);

        $served = $o->json('GET', $this->q('/api/v1/activity/served', '2026-11-11', '2026-11-12'))['data']['orders'];
        self::assertCount(4, $served);
        $t2 = array_values(array_filter($served, static fn (array $x): bool => $x['where'] === 'Tafel 2'))[0];
        self::assertSame(['Manager', ['Manager'], ['Manager'], [2]], [$t2['opened_by'], $t2['served_by'], $t2['paid_by'], $t2['tickets']]);
        $onlyKelner = $o->json('GET', $this->q('/api/v1/activity/served', '2026-11-11', '2026-11-12', '&user_id=' . $this->ids['waiter']))['data']['orders'];
        self::assertSame(['Tafel 1', 'Tafel 1'], array_column($onlyKelner, 'where'));

        // Tijdlijn van de geannuleerde tafel 3.
        $t3 = array_values(array_filter($served, static fn (array $x): bool => $x['where'] === 'Tafel 3'))[0];
        $tl = $o->json('GET', '/api/v1/activity/orders/' . $t3['order_uuid'] . '?location_id=' . $this->o['location'])['data'];
        self::assertSame('cancelled', $tl['order']['status']);
        self::assertSame(['Steak', 1, 'Manager', 'Manager', 'Verkeerd getikt'], [$tl['lines'][0]['product'], $tl['lines'][0]['quantity'], $tl['lines'][0]['sent_by'], $tl['lines'][0]['voided_by'], $tl['lines'][0]['void_reason']]);
        self::assertSame(['order.opened', 'send.created', 'line.voided', 'order.cancelled'], array_column($tl['events'], 'type'));

        // Alleen met reports.view.
        $kitchenUser = $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Zonder rechten', 'kelner@example.test', null, true);
        $k = $this->login('kelner@example.test');
        $k->json('GET', $this->q('/api/v1/activity', '2026-11-11', '2026-11-12'));
        self::assertContains($k->status(), [401, 403]);
        self::assertGreaterThan(0, $kitchenUser);
    }

    // ---------------------------------------------------------------- C

    public function testArchiveZipHasAllFilesChecksumsAndDetectsTampering(): void
    {
        $this->setUpShop();
        $d = $this->device();
        $this->twoDays($d);
        $o = $this->owner;

        self::assertSame(['previous_month' => '2026-10', 'downloaded' => false, 'has_data' => false],
            array_intersect_key($o->json('GET', '/api/v1/archive/status?location_id=' . $this->o['location'])['data'], ['previous_month' => 1, 'downloaded' => 1, 'has_data' => 1]));

        $o->json('GET', '/api/v1/archive/download?location_id=' . $this->o['location'] . '&period=2026-11');
        self::assertSame(200, $o->status());
        self::assertSame('application/zip', $o->last->header('content-type'));
        $files = self::unzip($o->last->content());
        $names = array_keys($files);
        foreach (['LEESMIJ.txt', 'CONTROLE.txt', 'tickets.csv', 'tickets.json', 'ticket_lines.json', 'ticket_vat.csv', 'ticket_payments.csv', 'z_reports.json',
            'fiscal_journal.csv', 'fiscal_journal.json', 'cash_sessions.csv', 'cash_movements.csv', 'terminal_payments.json', 'stock_movements.csv'] as $f) {
            self::assertContains($f, $names, $f);
        }
        $control = $files['CONTROLE.txt'];
        self::assertStringContainsString('Journaalcontrole: OK', $control);
        self::assertStringContainsString('tickets: 4', $control, '3 verkopen en 1 terugbetaling');
        self::assertStringContainsString('Journaalposities: 1 t/m 8', $control);
        preg_match_all('/^  ([0-9a-f]{64})  (\S+)\r?$/m', $control, $m, PREG_SET_ORDER);
        self::assertCount(20, $m);
        foreach ($m as [$all, $hash, $file]) {
            self::assertSame($hash, hash('sha256', $files[$file] ?? ''), $file);
        }
        $tickets = json_decode($files['tickets.json'], true);
        self::assertSame(['sale', 'sale', 'refund', 'sale'], array_column($tickets, 'ticket_type'));
        self::assertTrue(Uuid::isValid($tickets[0]['uuid']));
        self::assertStringStartsWith("\xEF\xBB\xBFid;uuid;ticket_type;number", $files['tickets.csv']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM POS_audit_log WHERE action = 'archive.downloaded'")->fetchColumn());

        // Iemand past een ticket aan in de database: het archief meldt het.
        $this->db->query("UPDATE POS_ticket_lines SET product_name = 'Water' WHERE product_name = 'Steak'");
        $o->json('GET', '/api/v1/archive/download?location_id=' . $this->o['location'] . '&period=2026');
        self::assertStringContainsString('Journaalcontrole: BROKEN', self::unzip($o->last->content())['CONTROLE.txt']);

        $o->json('GET', '/api/v1/archive/download?location_id=' . $this->o['location'] . '&period=2026-13');
        self::assertSame(422, $o->status());
    }

    // ---------------------------------------------------------------- D

    public function testStockFollowsSendsVoidsDeliveriesCountsAndAutoSoldOut(): void
    {
        $this->setUpShop();
        $d = $this->device();
        $o = $this->owner;
        $loc = $this->o['location'];
        $wine = $this->ids['product:Wijn'];
        // Glas = 0,2 fles; minimum 2 flessen; automatisch uitverkocht.
        $o->json('PUT', '/api/v1/stock/variants/' . $this->ids['wijn-glas'] . "?location_id=$loc", ['factor' => '0,2']);
        self::assertSame(200, $o->status());
        $o->json('PUT', "/api/v1/stock/products/$wine?location_id=$loc", ['unit' => 'fles', 'minimum' => '2', 'auto_soldout' => true]);
        self::assertSame(200, $o->status());
        $o->json('POST', "/api/v1/stock/products/$wine/delivery?location_id=$loc", ['quantity' => '3', 'reason' => 'Levering Colruyt']);
        self::assertSame(201, $o->status());

        $this->as($d, 'waiter');
        $order = $this->order($d, 't1', ['wijn-fles' => 1, 'wijn-glas' => 3, 'pils' => 2]);
        $stock = array_column($o->json('GET', "/api/v1/stock?location_id=$loc")['data']['products'], null, 'name');
        self::assertSame(3000 - 1000 - 600, $stock['Wijn']['on_hand_milli'], '3 − 1 fles − 3 × 0,2');
        self::assertSame(-2000, $stock['Pils']['on_hand_milli'], 'Alle producten worden gevolgd; nog niet geteld mag negatief');
        self::assertTrue($stock['Wijn']['low'], '1,4 < minimum 2');
        self::assertFalse($stock['Pils']['low'], 'Geen minimum, geen melding');
        self::assertSame([['product_id' => $wine, 'name' => 'Wijn', 'unit' => 'fles', 'on_hand_milli' => 1400, 'min_milli' => 2000]], $d->json('GET', '/api/v1/pos/stock/low')['data']['low']);

        // Glas annuleren: terug.
        $glass = array_values(array_filter($order['sends'][0]['lines'], static fn (array $l): bool => $l['variant_name'] === 'glas'))[0];
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/lines/' . $glass['id'] . '/void', ['reason' => 'Fout']);
        self::assertSame(2000, array_column($o->json('GET', "/api/v1/stock?location_id=$loc")['data']['products'], null, 'name')['Wijn']['on_hand_milli']);

        // Tot 0: automatisch uitverkocht (kassa krijgt een nieuwe catalogus).
        $version = (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$this->o['org']])->fetchColumn();
        $this->order($d, 't2', ['wijn-fles' => 2]);
        $avail = $this->db->query('SELECT v.name, s.is_available FROM POS_variant_location_settings s JOIN POS_product_variants v ON v.id = s.variant_id WHERE v.product_id = ? ORDER BY v.name', [$wine])->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(['fles' => 0, 'glas' => 0], array_map('intval', $avail));
        self::assertGreaterThan($version, (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$this->o['org']])->fetchColumn());

        // Telling: 6 flessen gevonden → beschikbaar en verschil bewaard.
        $r = $o->json('POST', "/api/v1/stock/products/$wine/count?location_id=$loc", ['counted' => '6', 'reason' => 'Inventaris'])['data'];
        self::assertSame(['product_id' => $wine, 'on_hand_milli' => 6000], $r);
        $avail = $this->db->query('SELECT s.is_available FROM POS_variant_location_settings s JOIN POS_product_variants v ON v.id = s.variant_id WHERE v.product_id = ?', [$wine])->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame([1, 1], array_map('intval', $avail));
        $moves = $o->json('GET', "/api/v1/stock/movements?location_id=$loc&product_id=$wine")['data']['movements'];
        self::assertSame(['count', 'sale', 'void', 'sale', 'sale', 'delivery'], array_column($moves, 'type'));
        self::assertSame([6000, 0, 2000, 1400, 2000, 3000], array_column($moves, 'on_hand_after_milli'));
        self::assertSame(['Eigenaar Café De Hoek', 'Manager', 'Manager', 'Kelner', 'Kelner', 'Eigenaar Café De Hoek'], array_column($moves, 'who'));

        // Correctie vraagt een reden; levering niet negatief; geen 0.
        $o->json('POST', "/api/v1/stock/products/$wine/delivery?location_id=$loc", ['quantity' => '-1', 'type' => 'correction']);
        self::assertSame(422, $o->status());
        $o->json('POST', "/api/v1/stock/products/$wine/delivery?location_id=$loc", ['quantity' => '-1']);
        self::assertSame(422, $o->status());
        $o->json('POST', "/api/v1/stock/products/$wine/delivery?location_id=$loc", ['quantity' => '0']);
        self::assertSame(422, $o->status());
        $o->json('POST', "/api/v1/stock/products/$wine/delivery?location_id=$loc", ['quantity' => '-1', 'type' => 'correction', 'reason' => 'Fles gebroken']);
        self::assertSame(201, $o->status());

        $o->json('GET', "/api/v1/stock/csv?location_id=$loc");
        self::assertStringContainsString("Dranken;Wijn;fles;5;2;ja;", $o->last->content());

        // Kelner (zonder stock.manage) kan in beheer niets wijzigen.
        $this->createUser($this->o['org'], $loc, 'waiter', 'Kelner2', 'k2@example.test', null, true);
        $k = $this->login('k2@example.test');
        $k->json('POST', "/api/v1/stock/products/$wine/delivery?location_id=$loc", ['quantity' => '1']);
        self::assertContains($k->status(), [401, 403]);
    }

    /**
     * Leest een ZIP met "stored" entries via de centrale directory en controleert de CRC32 van elk bestand.
     * Bewust zonder ZipArchive: die extensie is niet overal aanwezig.
     *
     * @return array<string, string>
     */
    private static function unzip(string $zip): array
    {
        $eocd = strrpos($zip, "PK\x05\x06");
        self::assertNotFalse($eocd, 'einde van de centrale directory');
        $end = unpack('vdisk/vcdisk/ventries/vtotal/Vsize/Voffset', substr($zip, $eocd + 4, 16));
        $pos = $end['offset'];
        $files = [];
        for ($i = 0; $i < $end['total']; $i++) {
            self::assertSame("PK\x01\x02", substr($zip, $pos, 4));
            $c = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/vint/Vext/Vlocal', substr($zip, $pos + 4, 42));
            $name = substr($zip, $pos + 46, $c['nlen']);
            self::assertSame(0, $c['method'], $name . ' is stored');
            $l = unpack('vnlen/velen', substr($zip, $c['local'] + 26, 4));
            $data = substr($zip, $c['local'] + 30 + $l['nlen'] + $l['elen'], $c['csize']);
            self::assertSame($c['crc'], crc32($data), 'CRC ' . $name);
            $files[$name] = $data;
            $pos += 46 + $c['nlen'] + $c['elen'] + $c['clen'];
        }
        return $files;
    }
}
