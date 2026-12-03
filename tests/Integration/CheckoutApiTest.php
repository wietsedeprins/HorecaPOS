<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 4: afrekenen, splitsen, samenvoegen, korting, terugbetaling, kassalade, X/Z en journaal.
 */
final class CheckoutApiTest extends ApiTestCase
{
    /** @var array<string, int> */
    private array $ids = [];
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    /** Pils € 3,33 (A, bar), steak € 24,00 (B, keuken), tafels 1–5, kelner, manager, barman. */
    private function setUpShop(): void
    {
        $this->o = $this->bootstrapOrganization();
        $this->owner = $this->login('eigenaar@example.test');
        $org = $this->o['org'];
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Kaart'])['data']['id'];
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Bar'], 'name' => 'Pils',
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 333]]]);
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Keuken'], 'name' => 'Steak',
            'tax_label_eat_in' => 'B', 'tax_label_take_away' => 'C', 'variants' => [['price_cents' => 2400]]]);
        $variants = $this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['pils'] = (int) $variants['Pils'];
        $this->ids['steak'] = (int) $variants['Steak'];
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 5]);
        $tables = $this->db->query('SELECT name, id FROM POS_tables WHERE location_id = ?', [$this->o['location']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['t1'] = (int) $tables['1'];
        $this->ids['t2'] = (int) $tables['2'];
        $this->ids['t3'] = (int) $tables['3'];
        $this->ids['waiter'] = $this->createUser($org, $this->o['location'], 'waiter', 'Kelner', null, '4826');
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Manager', null, '593712');
        $this->ids['bar'] = $this->createUser($org, $this->o['location'], 'bar', 'Barman', null, '7351');
    }

    private function device(string $ip = '192.0.2.80', string $name = 'Tablet'): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => $name, 'type' => 'tablet'])['data']['pairing_code'];
        $device = $this->client($ip);
        $device->json('POST', '/api/v1/device/pair', ['code' => $code]);

        return $device;
    }

    private function as(TestClient $device, string $who): void
    {
        $pins = ['waiter' => '4826', 'manager' => '593712', 'bar' => '7351'];
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids[$who], 'pin' => $pins[$who]]);
        self::assertSame(200, $device->status(), "Aanmelden als $who");
    }

    /** Bestelling aan een tafel: 2× pils + 1× steak = € 30,66. @return array<string, mixed> */
    private function order(TestClient $tablet, string $table = 't1', int $pils = 2, int $steak = 1): array
    {
        $lines = [];
        if ($pils > 0) {
            $lines[] = ['variant_id' => $this->ids['pils'], 'quantity' => $pils];
        }
        if ($steak > 0) {
            $lines[] = ['variant_id' => $this->ids['steak'], 'quantity' => $steak];
        }
        $order = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', [
            'batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids[$table]], 'lines' => $lines,
        ])['data'];
        self::assertSame(201, $tablet->status());

        return $order;
    }

    /** @return array<string, array<string, mixed>> productnaam => bestelregel */
    private function lines(array $order): array
    {
        $out = [];
        foreach ($order['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                $out[$l['product_name']] = $l;
            }
        }

        return $out;
    }

    private function openDrawer(TestClient $device, int $float = 10000): void
    {
        $device->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => $float]);
        self::assertSame(201, $device->status());
    }

    /** @param list<array<string, mixed>> $payments @return array<string, mixed>|null */
    private function pay(TestClient $device, array $lines, array $payments, array $extra = [], ?string $uuid = null): ?array
    {
        return $device->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => $uuid ?? Uuid::v7(), 'lines' => $lines, 'payments' => $payments] + $extra);
    }

    /** @return list<array{order_line_id: int, quantity: int}> */
    private function all(array $order): array
    {
        return array_map(static fn (array $l): array => ['order_line_id' => $l['id'], 'quantity' => $l['quantity']], array_values($this->lines($order)));
    }

    // ---------------------------------------------------------------- tests

    /** Sprint UI: tafeltegel toont wat nog open staat en wanneer er laatst besteld is; ★ Vaak volgt de verkoop. */
    public function testFloorShowsOutstandingAndLastSendAndFavoritesFollowSales(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $favorites = $tablet->json('GET', '/api/v1/pos/favorites')['data'];
        self::assertSame(200, $tablet->status());
        self::assertSame([], $favorites['product_ids'], 'Nog niets verkocht: geen ★ Vaak');

        $order = $this->order($tablet, 't1', 2, 1); // 2 pils + 1 steak
        $this->order($tablet, 't2', 3, 0);          // 3 pils
        $this->openDrawer($tablet);
        $lines = $this->lines($order);
        $this->pay($tablet, [['order_line_id' => $lines['Pils']['id'], 'quantity' => 2]], [['method' => 'card', 'amount_cents' => 666]]);
        self::assertSame(201, $tablet->status());

        $floor = $tablet->json('GET', '/api/v1/pos/floor')['data'];
        $t1 = array_values(array_filter($floor['tables'], fn (array $t): bool => $t['id'] === $this->ids['t1']))[0]['order'];
        self::assertSame(3066, $t1['total_cents']);
        self::assertSame(2400, $t1['outstanding_cents'], 'Na de deelbetaling staat alleen de steak nog open');
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $t1['last_sent_at']);

        $products = $this->db->query('SELECT p.name, p.id FROM POS_products p WHERE p.organization_id = ?', [$this->o['org']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame([(int) $products['Pils'], (int) $products['Steak']], $tablet->json('GET', '/api/v1/pos/favorites')['data']['product_ids'], 'Meest verkocht eerst (5 pils, 1 steak)');

        // Geannuleerde regels tellen niet mee.
        $this->as($tablet, 'manager');
        $tablet->json('POST', '/api/v1/pos/lines/' . $lines['Steak']['id'] . '/void', ['reason' => 'Verkeerd getikt']);
        self::assertSame(200, $tablet->status());
        self::assertSame([(int) $products['Pils']], $tablet->json('GET', '/api/v1/pos/favorites')['data']['product_ids']);

        // Alleen voor kassatoestellen, en alleen met een aangemelde medewerker.
        $this->as($tablet, 'waiter');
        $tablet->json('POST', '/api/v1/device/staff/lock');
        $tablet->json('GET', '/api/v1/pos/favorites');
        self::assertSame(401, $tablet->status());
    }

    public function testFullCashPaymentRoundsToFiveCentsClosesOrderAndIsIdempotent(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'waiter');
        $order = $this->order($tablet);
        self::assertSame(3066, $order['outstanding_cents']);

        $this->pay($tablet, $this->all($order), [['method' => 'cash', 'tendered_cents' => 5000]]);
        self::assertSame(409, $tablet->status());
        self::assertSame('drawer_closed', $tablet->json('GET', '/api/v1/pos/cash')['data']['session'] === null ? 'drawer_closed' : 'open');
        $tablet->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        self::assertSame(403, $tablet->status(), 'Kelner mag de lade niet openen (geen cash.drawer)');

        $this->as($tablet, 'manager');
        $this->openDrawer($tablet, 5000);
        $tablet->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 1]);
        self::assertSame(409, $tablet->status(), 'Maar één open lade per toestel');
        $this->as($tablet, 'waiter');

        $uuid = Uuid::v7();
        $ticket = $this->pay($tablet, $this->all($order), [['method' => 'cash', 'tendered_cents' => 5000]], [], $uuid)['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame(['sale', 1, 3066, -1, 3065], [$ticket['type'], $ticket['number'], $ticket['total_cents'], $ticket['rounding_cents'], $ticket['paid_cents']]);
        self::assertSame([['method' => 'cash', 'amount_cents' => 3065, 'tendered_cents' => 5000, 'change_cents' => 1935, 'tip_cents' => 0, 'reference' => null]], $ticket['payments']);
        self::assertSame([
            ['tax_label' => 'A', 'tax_rate_basis_points' => 2100, 'total_cents' => 666, 'net_cents' => 550, 'vat_cents' => 116],
            ['tax_label' => 'B', 'tax_rate_basis_points' => 1200, 'total_cents' => 2400, 'net_cents' => 2143, 'vat_cents' => 257],
        ], $ticket['vat']);
        self::assertStringContainsString('GEEN GELDIG BTW-KASTICKET', (string) $ticket['disclaimer']);
        self::assertSame('Café De Hoek', $ticket['header']['name']);

        $again = $this->pay($tablet, $this->all($order), [['method' => 'cash', 'tendered_cents' => 5000]], [], $uuid)['data'];
        self::assertSame(200, $tablet->status());
        self::assertTrue($again['replayed']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_tickets')->fetchColumn(), 'Tweede poging maakt niets dubbel');

        self::assertSame('closed', $this->db->query('SELECT status FROM POS_orders')->fetchColumn());
        $t1 = array_values(array_filter($tablet->json('GET', '/api/v1/pos/floor')['data']['tables'], fn (array $t): bool => $t['id'] === $this->ids['t1']))[0];
        self::assertNull($t1['order'], 'Tafel weer vrij');
        $this->as($tablet, 'manager');
        $session = $tablet->json('GET', '/api/v1/pos/cash')['data']['session'];
        self::assertSame(5000 + 3065, $session['expected_cents']);

        // Na afrekenen kan er niets meer bij of af.
        $tablet->json('POST', '/api/v1/pos/lines/' . $this->lines($order)['Pils']['id'] . '/void', ['reason' => 'test']);
        self::assertSame(409, $tablet->status());
    }

    public function testSplitByItemsAndSplitPaymentsAcrossCardAndCash(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        $order = $this->order($tablet);
        $l = $this->lines($order);

        // Persoon 1: één pils met de kaart (+ € 0,50 fooi).
        $t1 = $this->pay($tablet, [['order_line_id' => $l['Pils']['id'], 'quantity' => 1]], [['method' => 'card', 'amount_cents' => 333, 'tip_cents' => 50, 'reference' => '0042']])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame([333, 0, 50], [$t1['paid_cents'], $t1['rounding_cents'], $t1['tip_cents']]);
        $view = $tablet->json('GET', '/api/v1/pos/orders/' . $order['uuid'])['data'];
        self::assertSame('open', $view['status'], 'Nog niet alles betaald');
        self::assertSame(2733, $view['outstanding_cents']);
        self::assertSame(1, $this->lines($view)['Pils']['paid_quantity']);

        // Te veel kiezen kan niet.
        $this->pay($tablet, [['order_line_id' => $l['Pils']['id'], 'quantity' => 2]], [['method' => 'card', 'amount_cents' => 666]]);
        self::assertSame(409, $tablet->status());
        // Onvolledige betaling: fout, en er gaat geen ticketnummer verloren.
        $body = $this->pay($tablet, [['order_line_id' => $l['Pils']['id'], 'quantity' => 1], ['order_line_id' => $l['Steak']['id'], 'quantity' => 1]], [['method' => 'card', 'amount_cents' => 1000]]);
        self::assertSame(422, $tablet->status());
        self::assertStringContainsString('17,33', $body['error']['fields']['payments']);

        // Persoon 2: rest, € 10 met de kaart en de rest cash (17,33 → 17,35).
        $t2 = $this->pay($tablet, [['order_line_id' => $l['Pils']['id'], 'quantity' => 1], ['order_line_id' => $l['Steak']['id'], 'quantity' => 1]],
            [['method' => 'card', 'amount_cents' => 1000], ['method' => 'cash', 'tendered_cents' => 2000]])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame([2, 2733, 2, 2735], [$t2['number'], $t2['total_cents'], $t2['rounding_cents'], $t2['paid_cents']]);
        self::assertSame(265, $t2['payments'][1]['change_cents']);
        self::assertSame('closed', $tablet->json('GET', '/api/v1/pos/orders/' . $order['uuid'])['data']['status']);
        self::assertSame(10000 + 1735, $tablet->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'], 'Kaart en fooi op kaart gaan niet in de lade');
    }

    public function testOneTicketCanCombineOrdersOfTwoTables(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        $a = $this->order($tablet, 't1', 1, 0);
        $b = $this->order($tablet, 't2', 0, 1);
        $ticket = $this->pay($tablet, array_merge($this->all($a), $this->all($b)), [['method' => 'card', 'amount_cents' => 2733]])['data'];
        self::assertSame(201, $tablet->status());
        self::assertCount(2, $ticket['lines']);
        self::assertSame(['closed', 'closed'], $this->db->query('SELECT status FROM POS_orders ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testDiscountNeedsReasonAndManagerApprovalAndIsSpreadOverLines(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        $this->as($tablet, 'waiter');
        $order = $this->order($tablet);
        $discount = ['discount' => ['type' => 'percent', 'value' => 10]];

        $this->pay($tablet, $this->all($order), [['method' => 'card', 'amount_cents' => 2759]], $discount);
        self::assertSame(422, $tablet->status(), 'Reden verplicht');
        $body = $this->pay($tablet, $this->all($order), [['method' => 'card', 'amount_cents' => 2759]], $discount + ['reason' => 'Vaste klant']);
        self::assertSame([403, 'approval_required'], [$tablet->status(), $body['error']['code']]);
        $body = $this->pay($tablet, $this->all($order), [['method' => 'card', 'amount_cents' => 2759]], $discount + ['reason' => 'Vaste klant', 'approver_user_id' => $this->ids['waiter'], 'approver_pin' => '4826']);
        self::assertSame([403, 'approval_failed'], [$tablet->status(), $body['error']['code']], 'Kelner kan zichzelf niet goedkeuren');

        $ticket = $this->pay($tablet, $this->all($order), [['method' => 'card', 'amount_cents' => 2759]],
            $discount + ['reason' => 'Vaste klant', 'approver_user_id' => $this->ids['manager'], 'approver_pin' => '593712'])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame([3066, 307, 2759], [$ticket['gross_cents'], $ticket['discount_cents'], $ticket['total_cents']]);
        self::assertSame(2759, array_sum(array_column($ticket['lines'], 'total_cents')), 'Regels tellen op tot het totaal');
        self::assertSame(2759, array_sum(array_column($ticket['vat'], 'total_cents')), 'Btw-overzicht telt op tot het totaal');
        self::assertSame($this->ids['manager'], (int) $this->db->query('SELECT approved_by_user_id FROM POS_tickets')->fetchColumn());
        self::assertContains('ticket.discount', $this->auditActions($this->o['org']));

        // Regelkorting door een manager zelf: geen PIN nodig.
        $this->as($tablet, 'manager');
        $order2 = $this->order($tablet, 't2', 0, 1);
        $line = $this->lines($order2)['Steak'];
        $t2 = $this->pay($tablet, [['order_line_id' => $line['id'], 'quantity' => 1, 'discount' => ['type' => 'amount', 'value' => 400]]],
            [['method' => 'cash', 'tendered_cents' => 2000]], ['reason' => 'Te lang gewacht'])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame([400, 2000, 0], [$t2['discount_cents'], $t2['total_cents'], $t2['payments'][0]['change_cents']]);
    }

    public function testWaiterMergesTablesWithoutPayingAndPaysLaterOnOneTable(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        $this->as($tablet, 'waiter');
        $two = $this->order($tablet, 't2', 1, 0);
        $three = $this->order($tablet, 't3', 2, 1);
        // Aan tafel 3 is al één pils apart afgerekend; dat blijft betaald na het samenvoegen.
        $this->pay($tablet, [['order_line_id' => $this->lines($three)['Pils']['id'], 'quantity' => 1]], [['method' => 'card', 'amount_cents' => 333]]);

        $merged = $tablet->json('POST', "/api/v1/pos/orders/{$two['uuid']}/merge", ['source_uuid' => $three['uuid']])['data'];
        self::assertSame(200, $tablet->status(), 'Bediening mag samenvoegen');
        self::assertSame(['open', $two['number'], 333 + 666 + 2400, 333 + 333 + 2400], [$merged['status'], $merged['number'], $merged['total_cents'], $merged['outstanding_cents']]);
        self::assertCount(3, $merged['sends'], 'Keukenbonnen van tafel 3 verhuizen mee');
        self::assertSame(['merged', (int) $this->db->query('SELECT id FROM POS_orders WHERE order_number = ?', [$two['number']])->fetchColumn()],
            array_values($this->db->query('SELECT status, merged_into_order_id FROM POS_orders WHERE order_number = ?', [$three['number']])->fetch(\PDO::FETCH_NUM)), 'Bron verwijst naar het doel');
        $floor = $tablet->json('GET', '/api/v1/pos/floor')['data']['tables'];
        $byId = array_column($floor, 'order', 'id');
        self::assertNull($byId[$this->ids['t3']], 'Tafel 3 is vrij');
        self::assertSame(3399, $byId[$this->ids['t2']]['total_cents']);
        self::assertContains('order.merged', $this->auditActions($this->o['org']));

        // Verder bestellen op de oude bestelling kan niet meer; wel op de samengevoegde.
        $body = $tablet->json('POST', "/api/v1/pos/orders/{$three['uuid']}/sends", ['batch_uuid' => Uuid::v7(), 'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 1]]]);
        self::assertSame([409, 'order_merged'], [$tablet->status(), $body['error']['code']]);
        $tablet->json('POST', "/api/v1/pos/orders/{$two['uuid']}/merge", ['source_uuid' => $three['uuid']]);
        self::assertSame(409, $tablet->status(), 'Twee keer samenvoegen kan niet');

        // Alles in één keer afrekenen sluit de samengevoegde bestelling.
        $view = $tablet->json('GET', "/api/v1/pos/orders/{$two['uuid']}")['data'];
        $lines = [];
        foreach ($view['sends'] as $send) {
            foreach ($send['lines'] as $l) {
                if ($l['quantity'] > $l['paid_quantity']) {
                    $lines[] = ['order_line_id' => $l['id'], 'quantity' => $l['quantity'] - $l['paid_quantity']];
                }
            }
        }
        $ticket = $this->pay($tablet, $lines, [['method' => 'card', 'amount_cents' => 3066]])['data'];
        self::assertSame([201, 3066], [$tablet->status(), $ticket['total_cents']]);
        self::assertSame('closed', $tablet->json('GET', "/api/v1/pos/orders/{$two['uuid']}")['data']['status']);
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM POS_orders WHERE status = 'open'")->fetchColumn(), 'Geen open bestelling meer: Z-rapport kan');
    }

    public function testMergeRulesTakeAwayKitchenAndRights(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'waiter');
        $one = $this->order($tablet, 't1', 1, 0);
        $away = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'take_away'],
            'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 1]]])['data'];
        $body = $tablet->json('POST', "/api/v1/pos/orders/{$one['uuid']}/merge", ['source_uuid' => $away['uuid']]);
        self::assertSame([409, 'mode_mismatch'], [$tablet->status(), $body['error']['code']]);
        $tablet->json('POST', "/api/v1/pos/orders/{$one['uuid']}/merge", ['source_uuid' => $one['uuid']]);
        self::assertSame(422, $tablet->status());

        // Toogbestelling bij een tafel voegen kan wel (zelfde btw ter plaatse).
        $counter = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'],
            'lines' => [['variant_id' => $this->ids['steak'], 'quantity' => 1]]])['data'];
        $tablet->json('POST', "/api/v1/pos/orders/{$one['uuid']}/merge", ['source_uuid' => $counter['uuid']]);
        self::assertSame(200, $tablet->status());

        // Manager en eigenaar kunnen het ook; de keuken (geen orders.create) niet.
        $this->as($tablet, 'manager');
        $two = $this->order($tablet, 't2', 1, 0);
        $tablet->json('POST', "/api/v1/pos/orders/{$one['uuid']}/merge", ['source_uuid' => $two['uuid']]);
        self::assertSame(200, $tablet->status());
        $cook = $this->createUser($this->o['org'], $this->o['location'], 'kitchen', 'Kok', null, '6148');
        $three = $this->order($tablet, 't3', 1, 0);
        $tablet->json('POST', '/api/v1/device/staff/lock');
        $tablet->json('POST', '/api/v1/device/staff/login', ['user_id' => $cook, 'pin' => '6148']);
        self::assertContains($tablet->status(), [401, 403], 'Keuken kan zich niet aanmelden op een kassa');
        $tablet->json('POST', "/api/v1/pos/orders/{$one['uuid']}/merge", ['source_uuid' => $three['uuid']]);
        self::assertSame(401, $tablet->status(), 'Zonder aangemelde medewerker geen samenvoeging');
    }

    public function testProformaIsNumberedButDoesNotCountAsPayment(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'waiter');
        $order = $this->order($tablet);
        $pf = $tablet->json('POST', '/api/v1/pos/tickets/proforma', ['ticket_uuid' => Uuid::v7(), 'order_uuids' => [$order['uuid']]])['data'];
        self::assertSame(201, $tablet->status(), 'Pro forma kan zonder open lade');
        self::assertSame(['proforma', 1, 3066, []], [$pf['type'], $pf['number'], $pf['total_cents'], $pf['payments']]);
        self::assertStringContainsString('PRO FORMA', $pf['title']);
        $view = $tablet->json('GET', '/api/v1/pos/orders/' . $order['uuid'])['data'];
        self::assertSame(['open', 3066], [$view['status'], $view['outstanding_cents']]);
    }

    public function testRefundPartialThenRestNeedsRightsAndPaysOutOfDrawer(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet, 5000);
        $order = $this->order($tablet);
        $sale = $this->pay($tablet, $this->all($order), [['method' => 'cash']])['data'];
        self::assertSame(3065, $sale['payments'][0]['tendered_cents'], 'Zonder gegeven bedrag: gepast');
        $pilsLine = array_values(array_filter($sale['lines'], static fn (array $l): bool => $l['product_name'] === 'Pils'))[0];

        $this->as($tablet, 'waiter');
        $body = $tablet->json('POST', "/api/v1/pos/tickets/{$sale['id']}/refund", ['ticket_uuid' => Uuid::v7(), 'method' => 'cash', 'reason' => 'Lauw bier', 'lines' => [['ticket_line_id' => $pilsLine['id'], 'quantity' => 1]]]);
        self::assertSame([403, 'approval_required'], [$tablet->status(), $body['error']['code']]);
        $refund = $tablet->json('POST', "/api/v1/pos/tickets/{$sale['id']}/refund", ['ticket_uuid' => Uuid::v7(), 'method' => 'cash', 'reason' => 'Lauw bier',
            'lines' => [['ticket_line_id' => $pilsLine['id'], 'quantity' => 1]], 'approver_user_id' => $this->ids['manager'], 'approver_pin' => '593712'])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame(['refund', 1, 333, 2, 335, $sale['number']], [$refund['type'], $refund['number'], $refund['total_cents'], $refund['rounding_cents'], $refund['paid_cents'], $refund['refund_of']['number']]);
        self::assertStringContainsString('CREDIT', $refund['title']);

        $this->as($tablet, 'manager');
        $rest = $tablet->json('POST', "/api/v1/pos/tickets/{$sale['id']}/refund", ['ticket_uuid' => Uuid::v7(), 'method' => 'card', 'reason' => 'Klacht'])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame(2733, $rest['total_cents'], 'De rest: 1 pils + steak');
        self::assertSame(3066, (int) $this->db->query("SELECT SUM(total_cents) FROM POS_tickets WHERE ticket_type = 'refund'")->fetchColumn(), 'Nooit meer terug dan betaald');
        $tablet->json('POST', "/api/v1/pos/tickets/{$sale['id']}/refund", ['ticket_uuid' => Uuid::v7(), 'method' => 'card', 'reason' => 'Nog eens']);
        self::assertSame(409, $tablet->status());
        self::assertSame(5000 + 3065 - 335, $tablet->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents']);
        $lookup = $tablet->json('GET', '/api/v1/pos/tickets?type=sale&number=' . $sale['number'])['data']['tickets'][0];
        self::assertSame([2, 1], array_column($lookup['lines'], 'refunded_quantity'));
    }

    public function testCancelOrderIsBlockedOncePartlyPaid(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        $order = $this->order($tablet);
        $this->pay($tablet, [['order_line_id' => $this->lines($order)['Pils']['id'], 'quantity' => 1]], [['method' => 'card', 'amount_cents' => 333]]);
        $body = $tablet->json('POST', '/api/v1/pos/orders/' . $order['uuid'] . '/cancel', ['reason' => 'test']);
        self::assertSame([409, 'order_partly_paid'], [$tablet->status(), $body['error']['code']]);
        $body = $tablet->json('POST', '/api/v1/pos/lines/' . $this->lines($order)['Pils']['id'] . '/void', ['reason' => 'test']);
        self::assertSame([409, 'line_paid'], [$tablet->status(), $body['error']['code']], 'Een (deels) betaalde regel annuleren kan niet');
        $tablet->json('POST', '/api/v1/pos/lines/' . $this->lines($order)['Steak']['id'] . '/void', ['reason' => 'niet geleverd']);
        self::assertSame(200, $tablet->status(), 'Een onbetaalde regel annuleren kan wel');
    }

    public function testDrawerMovementsAndCloseWithCountedDifference(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'bar');
        $this->openDrawer($tablet, 15000);
        $tablet->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_out', 'amount_cents' => 2000, 'reason' => 'Bloemen']);
        self::assertSame(200, $tablet->status());
        $tablet->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_out', 'amount_cents' => 99999, 'reason' => 'Te veel']);
        self::assertSame(409, $tablet->status());
        $tablet->json('POST', '/api/v1/pos/cash/movements', ['type' => 'no_sale', 'reason' => 'Wisselgeld']);
        $s = $tablet->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => 12950, 'counts' => ['5000' => 2, '2000' => 1, '500' => 1, '50' => 9]])['data']['session'];
        self::assertSame(['closed', 13000, 12950, -50], [$s['status'], $s['expected_cents'], $s['counted_cents'], $s['difference_cents']]);
        self::assertNull($tablet->json('GET', '/api/v1/pos/cash')['data']['session']);
        self::assertContains('cash.closed', $this->auditActions($this->o['org']));
    }

    public function testXAndZReportsCloseTheDayAndNumberSequentially(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet, 5000);
        $order = $this->order($tablet);
        $sale = $this->pay($tablet, $this->all($order), [['method' => 'card', 'amount_cents' => 1066, 'tip_cents' => 100], ['method' => 'cash', 'tendered_cents' => 2000]])['data'];
        $tablet->json('POST', "/api/v1/pos/tickets/{$sale['id']}/refund", ['ticket_uuid' => Uuid::v7(), 'method' => 'card', 'reason' => 'Klacht',
            'lines' => [['ticket_line_id' => $sale['lines'][0]['id'], 'quantity' => 1]]]);
        $open = $this->order($tablet, 't2', 1, 0);

        $x = $tablet->json('GET', '/api/v1/pos/reports/x')['data'];
        self::assertSame(200, $tablet->status());
        self::assertSame(['X', 1, 1, 1, 1], [$x['kind'], $x['tickets']['sale']['count'], $x['tickets']['refund']['count'], $x['open_orders'], $x['open_drawers']]);
        self::assertSame([3066, 333, 3066 - 333, 100], [$x['sales']['total_cents'], $x['refunds']['total_cents'], $x['net_total_cents'], $x['tips_cents']]);
        self::assertSame(['card' => 1066 - 333, 'cash' => 2000], array_column($x['payments'], 'amount_cents', 'method'));

        $body = $tablet->json('POST', '/api/v1/pos/reports/z');
        self::assertSame([409, 'drawers_open'], [$tablet->status(), $body['error']['code']]);
        $tablet->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => 7000]);
        $body = $tablet->json('POST', '/api/v1/pos/reports/z');
        self::assertSame([409, 'orders_open'], [$tablet->status(), $body['error']['code']]);
        $tablet->json('POST', '/api/v1/pos/orders/' . $open['uuid'] . '/cancel', ['reason' => 'Vertrokken']);

        $this->as($tablet, 'waiter');
        $tablet->json('POST', '/api/v1/pos/reports/z');
        self::assertSame(403, $tablet->status());
        $this->as($tablet, 'manager');
        $z = $tablet->json('POST', '/api/v1/pos/reports/z')['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame(['Z', 1, '2026-11-11', 2733, 1, 1], [$z['kind'], $z['number'], $z['business_date'], $z['net_total_cents'], $z['voids']['count'], count($z['drawers'])]);
        self::assertSame(0, $z['drawers'][0]['difference_cents']);

        // Dag afgesloten: niet meer afrekenen of een tweede Z.
        $this->openDrawer($tablet, 0);
        $o3 = $this->order($tablet, 't3', 1, 0);
        $body = $this->pay($tablet, $this->all($o3), [['method' => 'card', 'amount_cents' => 333]]);
        self::assertSame([409, 'day_closed'], [$tablet->status(), $body['error']['code']]);
        $tablet->json('POST', '/api/v1/pos/reports/z');
        self::assertSame(409, $tablet->status());

        // Volgende bedrijfsdag (06:00 Brussel): afrekenen kan weer, Z #2 bevat alleen het nieuwe.
        $this->clock = new \App\Core\Clock\FixedClock('2026-11-12 05:00:00');
        $tablet->forgetCsrf();
        $this->as($tablet, 'manager');
        $t = $this->pay($tablet, $this->all($o3), [['method' => 'card', 'amount_cents' => 333]])['data'];
        self::assertSame([2, '2026-11-12'], [$t['number'], $t['business_date']], 'Verkoopnummer loopt door over de dagen (terugbetalingen hebben een eigen reeks)');
        $tablet->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => 0]);
        $z2 = $tablet->json('POST', '/api/v1/pos/reports/z')['data'];
        self::assertSame([2, '2026-11-12', 333, 1, 2, 2], [$z2['number'], $z2['business_date'], $z2['net_total_cents'], $z2['tickets']['sale']['count'], $z2['tickets']['sale']['first'], $z2['tickets']['sale']['last']]);

        // Back-office: lijst, detail en CSV.
        $owner = $this->login('eigenaar@example.test');
        $list = $owner->json('GET', '/api/v1/reports/z?location_id=' . $this->o['location'])['data']['reports'];
        self::assertSame([2, 1], array_column($list, 'number'));
        $owner->json('GET', "/api/v1/reports/z/{$z['id']}/csv");
        self::assertSame(200, $owner->status());
        $csv = (string) $owner->last?->content();
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString('Netto omzet;27,33', $csv);
        self::assertCount(2, $owner->json('GET', '/api/v1/tickets?location_id=' . $this->o['location'] . '&date=2026-11-11')['data']['tickets']);
    }

    public function testJournalVerifiesIntactAndDetectsTampering(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        for ($i = 0; $i < 3; $i++) {
            $o = $this->order($tablet, 't1', 1, 0);
            $this->pay($tablet, $this->all($o), [['method' => 'card', 'amount_cents' => 333]]);
        }
        $owner = $this->login('eigenaar@example.test');
        $loc = $this->o['location'];
        $r = $owner->json('POST', '/api/v1/journal/verify', ['location_id' => $loc])['data'];
        self::assertSame(['intact', 4, 4], [$r['status'], $r['checked'], $r['last_seq']], 'Lade + 3 tickets');
        self::assertSame([1, 2, 3, 4], array_map('intval', $this->db->query('SELECT journal_seq FROM POS_tickets UNION SELECT 1 ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN)));

        // Iemand wijzigt in phpMyAdmin de fooi van ticket 2.
        $this->db->query('UPDATE POS_tickets SET tip_cents = 500 WHERE number = 2');
        $r = $owner->json('POST', '/api/v1/journal/verify', ['location_id' => $loc])['data'];
        self::assertSame(['broken', 3], [$r['status'], $r['broken_at']]);
        self::assertStringContainsString('brontabel', (string) $r['problem']);
        $this->db->query('UPDATE POS_tickets SET tip_cents = 0 WHERE number = 2');

        // ...of past het journaal zelf aan.
        $this->db->query("UPDATE POS_fiscal_journal SET payload = REPLACE(payload, '\"total_cents\":333', '\"total_cents\":33') WHERE seq = 4");
        $r = $owner->json('POST', '/api/v1/journal/verify', ['location_id' => $loc])['data'];
        self::assertSame(['broken', 4], [$r['status'], $r['broken_at']]);
        self::assertStringContainsString('Inhoud gewijzigd', (string) $r['problem']);

        // ...of verwijdert de laatste rij.
        $this->db->query('DELETE FROM POS_fiscal_journal WHERE seq = 4');
        self::assertSame('broken', $owner->json('POST', '/api/v1/journal/verify', ['location_id' => $loc])['data']['status']);
    }

    public function testTenantIsolationForTicketsAndReports(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        $order = $this->order($tablet);
        $sale = $this->pay($tablet, $this->all($order), [['method' => 'card', 'amount_cents' => 3066]])['data'];

        $other = $this->bootstrapOrganization('Andere Zaak', 'ander@example.test');
        $otherOwner = $this->login('ander@example.test');
        $otherOwner->json('GET', "/api/v1/tickets/{$sale['id']}");
        self::assertSame(404, $otherOwner->status());
        $otherOwner->json('GET', '/api/v1/reports/x?location_id=' . $this->o['location']);
        self::assertSame(403, $otherOwner->status());
        $otherOwner->json('POST', '/api/v1/journal/verify', ['location_id' => $this->o['location']]);
        self::assertSame(403, $otherOwner->status());

        $code = $otherOwner->json('POST', '/api/v1/devices', ['location_id' => $other['location'], 'name' => 'T', 'type' => 'tablet'])['data']['pairing_code'];
        $foreign = $this->client('192.0.2.99');
        $foreign->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $mgr = $this->createUser($other['org'], $other['location'], 'manager', 'M2', null, '864213');
        $foreign->json('POST', '/api/v1/device/staff/login', ['user_id' => $mgr, 'pin' => '864213']);
        $foreign->json('GET', "/api/v1/pos/tickets/{$sale['id']}");
        self::assertSame(404, $foreign->status());
        $foreign->json('POST', "/api/v1/pos/tickets/{$sale['id']}/refund", ['ticket_uuid' => Uuid::v7(), 'method' => 'card', 'reason' => 'test']);
        self::assertSame(404, $foreign->status());
        $body = $this->pay($foreign, $this->all($order), [['method' => 'card', 'amount_cents' => 3066]]);
        self::assertSame(409, $foreign->status(), 'Geen lade');
        $foreign->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 0]);
        $body = $this->pay($foreign, $this->all($order), [['method' => 'card', 'amount_cents' => 3066]]);
        self::assertSame(422, $foreign->status(), 'Regels van een andere zaak zijn onbekend');
        self::assertNotNull($body);
    }
}
