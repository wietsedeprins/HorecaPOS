<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use App\Core\Http\Request;
use Tests\Support\TestClient;

final class OrderApiTest extends ApiTestCase
{
    /** @var array<string, int> */
    private array $ids = [];
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    /** Zaak met catalogus (pils 2 varianten bar, steak keuken met verplichte cuisson), 10 tafels, tablet + KDS. */
    private function setUpShop(): void
    {
        $this->o = $this->bootstrapOrganization();
        $this->owner = $this->login('eigenaar@example.test');
        $org = $this->o['org'];
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['bar'] = (int) $areas['Bar'];
        $this->ids['kitchen'] = (int) $areas['Keuken'];
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Kaart'])['data']['id'];
        $cuisson = $this->owner->json('POST', '/api/v1/catalog/modifier-groups', ['name' => 'Cuisson', 'min_select' => 1, 'max_select' => 1, 'modifiers' => [
            ['name' => 'Saignant'], ['name' => 'À point'],
        ]])['data']['id'];
        $extras = $this->owner->json('POST', '/api/v1/catalog/modifier-groups', ['name' => 'Extra\'s', 'min_select' => 0, 'max_select' => 2, 'modifiers' => [
            ['name' => 'Pepersaus', 'price_delta_cents' => 250], ['name' => 'Frietjes', 'price_delta_cents' => 400],
        ]])['data']['id'];
        $pils = $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $this->ids['bar'], 'name' => 'Pils',
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['name' => '25 cl', 'price_cents' => 300], ['name' => '33 cl', 'price_cents' => 400]]])['data']['id'];
        $steak = $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $this->ids['kitchen'], 'name' => 'Steak',
            'tax_label_eat_in' => 'B', 'tax_label_take_away' => 'C', 'variants' => [['price_cents' => 2400, 'take_away_price_cents' => 2200]], 'modifier_group_ids' => [$cuisson, $extras]])['data']['id'];
        $variants = $this->db->query('SELECT v.id FROM POS_product_variants v WHERE v.product_id IN (?, ?) ORDER BY v.id', [$pils, $steak])->fetchAll(\PDO::FETCH_COLUMN);
        [$this->ids['pils25'], $this->ids['pils33'], $this->ids['steak']] = array_map('intval', $variants);
        $mods = $this->db->query('SELECT name, id FROM POS_modifiers WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['saignant'] = (int) $mods['Saignant'];
        $this->ids['apoint'] = (int) $mods['À point'];
        $this->ids['peper'] = (int) $mods['Pepersaus'];
        $this->ids['friet'] = (int) $mods['Frietjes'];

        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 10]);
        $tables = $this->db->query('SELECT name, id FROM POS_tables WHERE location_id = ?', [$this->o['location']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['t1'] = (int) $tables['1'];
        $this->ids['t2'] = (int) $tables['2'];
        $this->ids['waiter'] = $this->createUser($org, $this->o['location'], 'waiter', 'Kelner', null, '4826');
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Manager', null, '593712');
        $this->ids['cook'] = $this->createUser($org, $this->o['location'], 'kitchen', 'Kok', null, '6148');
    }

    private function device(string $type = 'tablet', string $ip = '192.0.2.70'): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toestel ' . $type, 'type' => $type])['data']['pairing_code'];
        $device = $this->client($ip);
        $device->json('POST', '/api/v1/device/pair', ['code' => $code]);

        return $device;
    }

    private function staffLogin(TestClient $device, int $userId, string $pin): void
    {
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $userId, 'pin' => $pin]);
        self::assertSame(200, $device->status());
    }

    /** @return array<string, mixed> */
    private function sendTable1(TestClient $tablet, ?string $orderUuid = null, ?string $batch = null): array
    {
        $orderUuid ??= Uuid::v7();

        return (array) $tablet->json('POST', "/api/v1/pos/orders/$orderUuid/sends", [
            'batch_uuid' => $batch ?? Uuid::v7(),
            'order' => ['order_type' => 'table', 'table_id' => $this->ids['t1'], 'covers' => 2],
            'lines' => [
                ['variant_id' => $this->ids['pils33'], 'quantity' => 2],
                ['variant_id' => $this->ids['steak'], 'quantity' => 1, 'modifier_ids' => [$this->ids['saignant'], $this->ids['peper']], 'note' => 'zonder zout', 'course' => 2],
            ],
        ]);
    }

    public function testSendCreatesOrderWithSnapshotsSendsPerAreaAndIsIdempotent(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $orderUuid = Uuid::v7();
        $batch = Uuid::v7();

        $order = $this->sendTable1($tablet, $orderUuid, $batch)['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame(1, $order['number']);
        self::assertSame('2026-11-11', $order['business_date']);
        self::assertSame(2 * 400 + (2400 + 250), $order['total_cents']);
        self::assertCount(2, $order['sends'], 'Eén verzending voor de bar, één voor de keuken');
        $steak = $order['sends'][1]['lines'][0];
        self::assertSame(['Saignant', 'Pepersaus'], array_column($steak['modifiers'], 'name'));
        self::assertSame(['B', 1200, 2400, 250, 'zonder zout'], [$steak['tax_label'], $steak['tax_rate_basis_points'], $steak['unit_price_cents'], $steak['modifiers_price_cents'], $steak['note']]);
        self::assertSame(2, $order['sends'][1]['course']);

        // Tweede poging met dezelfde batch (verbinding viel weg): niets dubbel.
        $again = $this->sendTable1($tablet, $orderUuid, $batch)['data'];
        self::assertSame(200, $tablet->status());
        self::assertTrue($again['replayed']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders')->fetchColumn());
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines')->fetchColumn());

        // Prijswijziging na het bestellen verandert de lopende bestelling niet.
        $this->db->query('UPDATE POS_product_variants SET price_cents = 999 WHERE id = ?', [$this->ids['pils33']]);
        self::assertSame(2 * 400 + 2650, $tablet->json('GET', "/api/v1/pos/orders/$orderUuid")['data']['total_cents']);

        // Nieuwe ronde op dezelfde bestelling.
        $tablet->json('POST', "/api/v1/pos/orders/$orderUuid/sends", ['batch_uuid' => Uuid::v7(), 'lines' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1]]]);
        self::assertSame(200, $tablet->status());
        self::assertSame(3, (int) $this->db->query('SELECT MAX(sequence) FROM POS_order_sends')->fetchColumn());
    }

    public function testOneOpenOrderPerTableAndCounterOrders(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $this->sendTable1($tablet);
        $body = $this->sendTable1($tablet);
        self::assertSame(409, $tablet->status());
        self::assertSame('table_occupied', $body['error']['code']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders')->fetchColumn(), 'Rollback: geen halve bestelling');

        foreach (['counter', 'take_away'] as $i => $type) {
            $o = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => $type],
                'lines' => [['variant_id' => $this->ids['steak'], 'quantity' => 1, 'modifier_ids' => [$this->ids['apoint']]]]])['data'];
            self::assertSame(201, $tablet->status());
            self::assertSame($i + 2, $o['number'], 'Volgnummer loopt door');
            self::assertNull($o['table']);
            if ($type === 'take_away') {
                $line = $o['sends'][0]['lines'][0];
                self::assertSame(['C', 600, 2200], [$line['tax_label'], $line['tax_rate_basis_points'], $line['unit_price_cents']], 'Meenemen: label C en meeneemprijs');
            }
        }
        $floor = $tablet->json('GET', '/api/v1/pos/floor')['data'];
        self::assertCount(2, $floor['counter_orders']);
        $t1 = array_values(array_filter($floor['tables'], fn (array $t): bool => $t['id'] === $this->ids['t1']))[0];
        self::assertSame(1, $t1['order']['number']);
    }

    public function testLineValidation(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $cases = [
            'verplichte cuisson ontbreekt' => [['variant_id' => $this->ids['steak'], 'quantity' => 1], 'lines.0.modifier_ids'],
            'twee cuissons' => [['variant_id' => $this->ids['steak'], 'quantity' => 1, 'modifier_ids' => [$this->ids['saignant'], $this->ids['apoint']]], 'lines.0.modifier_ids'],
            'extra van ander product' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1, 'modifier_ids' => [$this->ids['peper']]], 'lines.0.modifier_ids'],
            'aantal 0' => [['variant_id' => $this->ids['pils25'], 'quantity' => 0], 'lines.0.quantity'],
            'onbekende variant' => [['variant_id' => 999999, 'quantity' => 1], 'lines.0.variant_id'],
        ];
        foreach ($cases as $label => [$line, $field]) {
            $body = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [$line]]);
            self::assertSame(422, $tablet->status(), $label);
            self::assertArrayHasKey($field, $body['error']['fields'], $label);
        }
        // Uitverkocht
        $this->owner->json('PUT', "/api/v1/catalog/variants/{$this->ids['pils25']}/locations/{$this->o['location']}", ['is_available' => false]);
        $body = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1]]]);
        self::assertSame(422, $tablet->status());
        self::assertStringContainsString('Uitverkocht', $body['error']['fields']['lines.0.variant_id']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders')->fetchColumn(), 'Geen bestelling bij fouten');
    }

    public function testPermissionsAndKitchenCannotOrder(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'lines' => []]);
        self::assertSame(401, $tablet->status(), 'Zonder PIN');
        $kds = $this->device('kds', '192.0.2.71');
        $this->staffLogin($kds, $this->ids['cook'], '6148');
        $kds->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1]]]);
        self::assertSame(403, $kds->status(), 'Op een keukenscherm wordt niet besteld');
        $this->owner->json('GET', '/api/v1/pos/floor');
        self::assertSame(401, $this->owner->status(), 'Back-office-sessie is geen toestel');
    }

    public function testVoidNeedsManagerApprovalAndIsAudited(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $order = $this->sendTable1($tablet)['data'];
        $lineId = $order['sends'][0]['lines'][0]['id'];

        $body = $tablet->json('POST', "/api/v1/pos/lines/$lineId/void", ['reason' => 'Verkeerd getikt']);
        self::assertSame(403, $tablet->status());
        self::assertSame('approval_required', $body['error']['code']);
        $body = $tablet->json('POST', "/api/v1/pos/lines/$lineId/void", ['reason' => 'Verkeerd getikt', 'approver_user_id' => $this->ids['manager'], 'approver_pin' => '0000']);
        self::assertSame('approval_failed', $body['error']['code']);
        $body = $tablet->json('POST', "/api/v1/pos/lines/$lineId/void", ['reason' => 'Verkeerd getikt', 'approver_user_id' => $this->ids['waiter'], 'approver_pin' => '4826']);
        self::assertSame('approval_failed', $body['error']['code'], 'Kelner kan zichzelf niet goedkeuren');

        $view = $tablet->json('POST', "/api/v1/pos/lines/$lineId/void", ['reason' => 'Verkeerd getikt', 'approver_user_id' => $this->ids['manager'], 'approver_pin' => '593712'])['data'];
        self::assertSame(200, $tablet->status());
        self::assertSame(2650, $view['total_cents'], 'Geannuleerde regel telt niet mee');
        self::assertNotNull($view['sends'][0]['lines'][0]['voided_at']);
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines')->fetchColumn(), 'Regel blijft bestaan (append-only)');
        $audit = json_decode((string) $this->db->query("SELECT details FROM POS_audit_log WHERE action = 'order.line.voided'")->fetchColumn(), true);
        self::assertSame(['Pils 33 cl', 2, 'Verkeerd getikt', $this->ids['manager']], [$audit['product'], $audit['quantity'], $audit['reason'], $audit['approved_by']]);

        $tablet->json('POST', "/api/v1/pos/lines/$lineId/void", ['reason' => 'Nog eens', 'approver_user_id' => $this->ids['manager'], 'approver_pin' => '593712']);
        self::assertSame(409, $tablet->status(), 'Niet twee keer annuleren');
    }

    public function testCancelAndMove(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->staffLogin($tablet, $this->ids['manager'], '593712');
        $uuid = Uuid::v7();
        $this->sendTable1($tablet, $uuid);

        $moved = $tablet->json('POST', "/api/v1/pos/orders/$uuid/move", ['table_id' => $this->ids['t2']])['data'];
        self::assertSame('2', $moved['table']['name']);
        $this->sendTable1($tablet); // tafel 1 is nu vrij
        self::assertSame(201, $tablet->status());
        $tablet->json('POST', "/api/v1/pos/orders/$uuid/move", ['table_id' => $this->ids['t1']]);
        self::assertSame(409, $tablet->status(), 'Tafel 1 is weer bezet');

        $cancelled = $tablet->json('POST', "/api/v1/pos/orders/$uuid/cancel", ['reason' => 'Klant vertrokken'])['data'];
        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame(0, $cancelled['total_cents']);
        $tablet->json('POST', "/api/v1/pos/orders/$uuid/sends", ['batch_uuid' => Uuid::v7(), 'lines' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1]]]);
        self::assertSame(409, $tablet->status(), 'Geannuleerde bestelling aanvullen kan niet');
        self::assertContains('order.cancelled', $this->auditActions($this->o['org']));
    }

    public function testKitchenDisplayPerAreaEtagAndBump(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $kds = $this->device('kds', '192.0.2.72');
        $kdsId = (int) $this->db->query("SELECT id FROM POS_devices WHERE type = 'kds'")->fetchColumn();
        $this->owner->json('PUT', "/api/v1/devices/$kdsId/production-areas", ['area_ids' => [$this->ids['kitchen']]]);
        self::assertSame(200, $this->owner->status());

        self::assertSame([], $kds->json('GET', '/api/v1/kds')['data']['sends']);
        $etag = (string) $kds->last->header('ETag');
        $this->sendTable1($tablet);

        $board = $kds->json('GET', '/api/v1/kds')['data']['sends'];
        self::assertNotSame($etag, $kds->last->header('ETag'));
        self::assertCount(1, $board, 'Alleen de keukenverzending, niet de bar');
        self::assertSame('Steak', $board[0]['lines'][0]['product_name']);
        self::assertSame(['Saignant', 'Pepersaus'], $board[0]['lines'][0]['modifiers']);
        self::assertSame('1', $board[0]['table']);
        $sendId = $board[0]['id'];

        $etag = (string) $kds->last->header('ETag');
        $response = $this->app($kds->session)->handle(new Request('GET', '/api/v1/kds', [], [], ['If-None-Match' => $etag], $kds->cookies, ['REMOTE_ADDR' => $kds->ip]));
        self::assertSame(304, $response->status(), 'Niets nieuws');

        $kds->json('POST', "/api/v1/kds/sends/$sendId/status", ['status' => 'in_progress']);
        self::assertSame(401, $kds->status(), 'Status wijzigen vraagt een PIN');
        $this->staffLogin($kds, $this->ids['cook'], '6148');
        $this->clock->advance(600);
        $kds->json('POST', "/api/v1/kds/sends/$sendId/status", ['status' => 'ready']);
        self::assertSame(200, $kds->status(), 'Geen auto-lock op het keukenscherm (10 min later)');

        $floor = $tablet->json('GET', '/api/v1/pos/floor');
        self::assertSame(401, $tablet->status(), 'Tablet vergrendelde wel automatisch');
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $t1 = array_values(array_filter($tablet->json('GET', '/api/v1/pos/floor')['data']['tables'], fn (array $t): bool => $t['id'] === $this->ids['t1']))[0];
        self::assertTrue($t1['order']['ready'], 'Bediening ziet dat het klaar is');

        $kds->json('POST', "/api/v1/kds/sends/$sendId/status", ['status' => 'served']);
        self::assertSame(200, $kds->status());
        self::assertSame([], $kds->json('GET', '/api/v1/kds')['data']['sends'], 'Opgediend verdwijnt van het bord');
        $waiterOnKds = $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Kelner2', null, '7351');
        $tablet->json('POST', "/api/v1/pos/sends/$sendId/status", ['status' => 'in_progress']);
        self::assertSame(403, $tablet->status(), 'Bediening mag geen keukenstatus zetten');
        self::assertGreaterThan(0, $waiterOnKds);
    }

    public function testBusinessDayChangesAtFiveInTheMorningBrusselsTime(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        // 03:30 UTC = 04:30 in Brussel (winteruur): nog de bedrijfsdag van gisteren.
        $this->clock = new \App\Core\Clock\FixedClock('2026-11-12 03:30:00');
        $tablet->forgetCsrf(); // sessie verliep door de tijdsprong (idle time-out): nieuw CSRF-token
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $a = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1]]])['data'];
        self::assertSame(['2026-11-11', 1], [$a['business_date'], $a['number']]);
        // 04:30 UTC = 05:30 Brussel: nieuwe dag, nummering herbegint.
        $this->clock = new \App\Core\Clock\FixedClock('2026-11-12 04:30:00');
        $tablet->forgetCsrf();
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $b = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1]]])['data'];
        self::assertSame(['2026-11-12', 1], [$b['business_date'], $b['number']]);

        $owner = $this->login('eigenaar@example.test'); // oude beheersessie verliep door de tijdsprong
        $owner->json('PUT', "/api/v1/locations/{$this->o['location']}/settings", ['business_day_starts_at' => '25:00']);
        self::assertSame(422, $owner->status());
        $owner->json('PUT', "/api/v1/locations/{$this->o['location']}/settings", ['business_day_starts_at' => '06:00']);
        self::assertSame(200, $owner->status());
        self::assertSame('06:00:00', $this->db->query('SELECT business_day_starts_at FROM POS_locations WHERE id = ?', [$this->o['location']])->fetchColumn());
    }

    public function testTenantIsolation(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->staffLogin($tablet, $this->ids['waiter'], '4826');
        $uuid = Uuid::v7();
        $order = $this->sendTable1($tablet, $uuid)['data'];

        $b = $this->bootstrapOrganization('Zaak B', 'b@example.test');
        $ownerB = $this->login('b@example.test');
        $code = $ownerB->json('POST', '/api/v1/devices', ['location_id' => $b['location'], 'name' => 'B', 'type' => 'tablet'])['data']['pairing_code'];
        $tabletB = $this->client('192.0.2.99');
        $tabletB->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $managerB = $this->createUser($b['org'], $b['location'], 'manager', 'Manager B', null, '593712');
        $this->staffLogin($tabletB, $managerB, '593712');

        $tabletB->json('GET', "/api/v1/pos/orders/$uuid");
        self::assertSame(404, $tabletB->status());
        $tabletB->json('POST', "/api/v1/pos/orders/$uuid/sends", ['batch_uuid' => Uuid::v7(), 'lines' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1]]]);
        self::assertContains($tabletB->status(), [404, 409, 422], 'Geen toegang tot bestelling van zaak A');
        $tabletB->json('POST', '/api/v1/pos/lines/' . $order['sends'][0]['lines'][0]['id'] . '/void', ['reason' => 'test']);
        self::assertSame(404, $tabletB->status());
        $tabletB->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids['t2']], 'lines' => [['variant_id' => $this->ids['pils25'], 'quantity' => 1]]]);
        self::assertSame(422, $tabletB->status(), 'Tafel en product van zaak A');
        self::assertSame([], $tabletB->json('GET', '/api/v1/pos/floor')['data']['counter_orders']);
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines')->fetchColumn());
    }
}
