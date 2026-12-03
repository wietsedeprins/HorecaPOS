<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\TestClient;

/**
 * Sprint 15 (T1–T5): QR-bestellen zonder tafel ("QR-punt": toog, feesttent, evenement).
 */
final class QrPointTest extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->appConfig = ['app.url' => 'https://app.example.test'];
        $this->o = $this->bootstrapOrganization('Café Punt');
        $this->owner = $this->login('eigenaar@example.test');
        $o = $this->owner;
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt']);
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$this->o['org']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $cat = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Bar'], 'name' => 'Pils', 'variants' => [['price_cents' => 250]]]);
        $this->ids['pils'] = (int) $this->db->query('SELECT id FROM POS_product_variants WHERE organization_id = ?', [$this->o['org']])->fetchColumn();
        $this->ids['manager'] = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Mia', null, '593712');
        $o->json('PUT', '/api/v1/qr/settings?location_id=' . $this->o['location'], ['enabled' => true, 'only_when_open' => false]);
    }

    private function device(): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.160');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['manager'], 'pin' => '593712']);

        return $d;
    }

    /** @return array<string, string> naam => code */
    private function codes(): array
    {
        $out = [];
        foreach ($this->owner->json('POST', '/api/v1/qr/cards?location_id=' . $this->o['location'])['data']['cards'] as $c) {
            if ($c['kind'] === 'point') {
                $out[$c['table']] = substr($c['url'], strlen('https://app.example.test/t/'));
            }
        }

        return $out;
    }

    private function place(TestClient $g, string $code, array $extra = []): array
    {
        return $g->json('POST', "/api/v1/guest/$code/orders", ['lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 2]]] + $extra, false);
    }

    public function testPointOrderBecomesCounterOrderWithGuestName(): void
    {
        $r = $this->owner->json('POST', '/api/v1/qr/points?location_id=' . $this->o['location'], ['name' => 'Feesttent']);
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());
        $this->owner->json('POST', '/api/v1/qr/points?location_id=' . $this->o['location'], ['name' => 'Feesttent']);
        self::assertSame(422, $this->owner->status(), 'Naam bestaat al');
        $admin = $this->owner->json('GET', '/api/v1/qr?location_id=' . $this->o['location'])['data'];
        self::assertSame([['Feesttent', true, true]], array_map(static fn (array $p): array => [$p['name'], $p['active'], $p['has_code']], $admin['points']));
        $code = $this->codes()['Feesttent'];
        self::assertStringStartsWith('P', $code);
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM POS_qr_points WHERE qr_token_encrypted = ? OR qr_token_hash = ?", [$code, $code])->fetchColumn(), 'Alleen versleuteld bewaard');

        $guest = $this->client('203.0.113.70');
        $menu = $guest->json('GET', "/api/v1/guest/$code/menu", [], false)['data'];
        self::assertSame(['Feesttent', 'point', true, 'Feesttent', null], [$menu['table'], $menu['kind'], $menu['needs_name'], $menu['pickup'], $menu['bill']]);

        // Zonder voornaam gaat het niet; met: wachten op bevestiging.
        $this->place($guest, $code);
        self::assertSame(422, $guest->status());
        $g = $this->place($guest, $code, ['guest_name' => 'Jan'])['data'];
        self::assertSame(201, $guest->status(), $guest->last->content());
        self::assertSame(['pending', 'Jan', null], [$g['status'], $g['guest_name'], $g['number']]);
        // Hetzelfde toestel moet even wachten; een ander toestel aan hetzelfde punt niet.
        $this->place($guest, $code, ['guest_name' => 'Jan']);
        self::assertSame(429, $guest->status());
        $els = $this->client('203.0.113.71');
        $this->place($els, $code, ['guest_name' => 'Els']);
        self::assertSame(201, $els->status(), 'Veel gasten aan één punt');

        // De kassa aanvaardt: een toogbestelling met de naam van de gast.
        $d = $this->device();
        $list = $d->json('GET', '/api/v1/pos/guest-orders')['data'];
        self::assertSame(2, $list['pending']);
        $first = array_values(array_filter($list['orders'], static fn (array $o): bool => $o['guest_name'] === 'Jan'))[0];
        self::assertSame([null, 'Feesttent'], [$first['table'], $first['point']['name']]);
        $order = $d->json('POST', '/api/v1/pos/guest-orders/' . $first['id'] . '/accept')['data'];
        self::assertSame(200, $d->status(), $d->last->content());
        self::assertSame(['counter', 'Jan', null, 500], [$order['order_type'], $order['label'], $order['table'], $order['total_cents']]);
        $st = $guest->json('GET', "/api/v1/guest/$code/orders/" . $g['id'], [], false)['data'];
        self::assertSame(['accepted', $order['number']], [$st['status'], $st['number']], 'De gast ziet zijn bestelnummer');
        foreach ($order['sends'] as $s) {
            $d->json('POST', '/api/v1/pos/sends/' . $s['id'] . '/status', ['status' => 'ready']);
        }
        self::assertSame('ready', $guest->json('GET', "/api/v1/guest/$code/orders/" . $g['id'], [], false)['data']['status']);
        $floor = $d->json('GET', '/api/v1/pos/floor')['data'];
        self::assertSame(['Jan'], array_column($floor['counter_orders'], 'label'), 'Bij "Toog en meenemen" met de naam');
    }

    public function testPointBoundToEventAndSwitchedOff(): void
    {
        $q = '?location_id=' . $this->o['location'];
        $event = $this->owner->json('POST', '/api/v1/events' . $q, ['name' => 'Zomerfuif', 'starts_on' => '2026-11-11', 'ends_on' => '2026-11-12'])['data']['id'];
        $id = $this->owner->json('POST', '/api/v1/qr/points' . $q, ['name' => 'Fuiftent', 'event_id' => $event])['data']['id'];
        $code = $this->codes()['Fuiftent'];
        $guest = $this->client('203.0.113.72');
        $menu = $guest->json('GET', "/api/v1/guest/$code/menu", [], false)['data'];
        self::assertFalse($menu['available']);
        self::assertStringContainsString('Zomerfuif', (string) $menu['message']);
        $this->place($guest, $code, ['guest_name' => 'Jan']);
        self::assertSame(409, $guest->status());

        // Evenement actief: bestellen kan.
        $this->owner->json('POST', "/api/v1/events/$event/activate" . $q);
        self::assertTrue($guest->json('GET', "/api/v1/guest/$code/menu", [], false)['data']['available'], $guest->last->content());

        // Uitgezet of nieuwe code.
        $this->owner->json('PUT', "/api/v1/qr/points/$id", ['name' => 'Fuiftent', 'event_id' => $event, 'active' => false]);
        self::assertFalse($guest->json('GET', "/api/v1/guest/$code/menu", [], false)['data']['available']);
        $this->owner->json('POST', "/api/v1/qr/points/$id/new-code");
        $guest->json('GET', "/api/v1/guest/$code/menu", [], false);
        self::assertSame(404, $guest->status());

        // Andere vereniging: geen toegang tot dit punt.
        $this->bootstrapOrganization('Café Ander', 'ander@example.test');
        $other = $this->login('ander@example.test');
        $other->json('PUT', "/api/v1/qr/points/$id", ['name' => 'Gekaapt']);
        self::assertSame(404, $other->status());
        $other->json('POST', "/api/v1/qr/points/$id/new-code");
        self::assertSame(404, $other->status());
        $other->json('POST', '/api/v1/qr/points?location_id=' . $this->o['location'], ['name' => 'Indringer']);
        self::assertSame(403, $other->status());
        self::assertSame('Fuiftent', $this->db->query('SELECT name FROM POS_qr_points WHERE id = ?', [$id])->fetchColumn());
    }
}
