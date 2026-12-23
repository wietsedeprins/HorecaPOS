<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use App\Modules\Catalog\MenuMath;
use Tests\Support\TestClient;

/**
 * Sprint 26 (kiosk B): betalen met een QR-code (Bancontact via Mollie), betaalwijzen en taal per
 * kiosk, vertalingen, menu's met een eigen prijs (kassa en kiosk) en suggesties.
 */
final class Sprint26Test extends ApiTestCase
{
    /** @var array<string, int> */
    private array $ids = [];
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    private function setUpShop(): void
    {
        $this->o = $this->bootstrapOrganization();
        $this->owner = $this->login('eigenaar@example.test');
        $org = $this->o['org'];
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['cat'] = (int) $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Eten'])['data']['id'];
        $product = function (string $name, int $price, array $extra = [], ?int $takeAway = null): int {
            $body = $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $this->ids['cat'], 'name' => $name,
                'tax_label_eat_in' => 'B', 'tax_label_take_away' => 'C', 'variants' => [['price_cents' => $price, 'take_away_price_cents' => $takeAway]]] + $extra);
            self::assertSame(201, $this->owner->status(), json_encode($body));
            $this->ids['p:' . $name] = (int) $body['data']['id'];

            return (int) $this->db->query('SELECT id FROM POS_product_variants WHERE product_id = ?', [$body['data']['id']])->fetchColumn();
        };
        $kitchen = ['production_area_id' => (int) $areas['Keuken']];
        $this->ids['burger'] = $product('Burger', 900, $kitchen + ['on_kiosk' => true], 850);
        $this->ids['veggie'] = $product('Veggie burger', 950, $kitchen + ['on_kiosk' => true]);
        $this->ids['frieten'] = $product('Frieten', 350, $kitchen); // alleen in het menu op de kiosk
        $this->ids['cola'] = $product('Cola', 300, ['on_kiosk' => true]);
        $this->ids['milkshake'] = $product('Milkshake', 450);
        $this->ids['pils'] = $product('Pils', 300, ['contains_alcohol' => true]);
    }

    private function kiosk(string $name = 'Kiosk inkom'): TestClient
    {
        $data = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => $name, 'type' => 'kiosk'])['data'];
        self::assertSame(201, $this->owner->status());
        $kiosk = $this->client('192.0.2.' . (40 + count($this->ids)));
        $kiosk->json('POST', '/api/v1/device/pair', ['code' => $data['pairing_code']]);
        self::assertSame(200, $kiosk->status());
        $this->ids['device:' . $name] = (int) $data['device_id'];

        return $kiosk;
    }

    /** Kassa met een aangemelde manager en een open kassalade. */
    private function register(): TestClient
    {
        $manager = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Manager', null, '593712');
        $data = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'pos'])['data'];
        $pos = $this->client('192.0.2.90');
        $pos->json('POST', '/api/v1/device/pair', ['code' => $data['pairing_code']]);
        $this->ids['device:Toog'] = (int) $data['device_id'];
        $pos->json('POST', '/api/v1/device/staff/login', ['user_id' => $manager, 'pin' => '593712']);
        self::assertSame(200, $pos->status(), $pos->last?->content());
        $pos->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);

        return $pos;
    }

    /** @return array<string, mixed> */
    private function kioskOrder(TestClient $kiosk, array $lines, string $method = 'card', string $mode = 'take_away', ?string $uuid = null): array
    {
        return $kiosk->json('POST', '/api/v1/kiosk/orders', ['uuid' => $uuid ?? Uuid::v7(), 'service_mode' => $mode, 'method' => $method, 'lines' => $lines]);
    }

    /** Menu "Burgermenu": burger of veggie (+0,50) / frieten / cola of milkshake (+1,00), 12,00 (meenemen 11,00). */
    private function menu(bool $onKiosk = false): int
    {
        $body = $this->owner->json('POST', '/api/v1/catalog/menus', [
            'name' => 'Burgermenu', 'category_id' => $this->ids['cat'], 'price_cents' => 1200, 'take_away_price_cents' => 1100, 'on_kiosk' => $onKiosk,
            'slots' => [
                ['name' => 'Burger', 'options' => [['variant_id' => $this->ids['burger']], ['variant_id' => $this->ids['veggie'], 'extra_cents' => 50]]],
                ['name' => 'Bijgerecht', 'options' => [['variant_id' => $this->ids['frieten']]]],
                ['name' => 'Drank', 'options' => [['variant_id' => $this->ids['cola']], ['variant_id' => $this->ids['milkshake'], 'extra_cents' => 100]]],
            ],
        ]);
        self::assertSame(201, $this->owner->status(), json_encode($body));

        return (int) $body['data']['id'];
    }

    /** @return array<int, int> slot-positie => slot_id */
    private function slots(int $menuId): array
    {
        return array_map('intval', $this->db->query('SELECT position, id FROM POS_menu_slots WHERE menu_id = ? ORDER BY position', [$menuId])->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /** @return list<array<string, mixed>> */
    private function menuLines(int $menuId, array $variants, ?string $group = null, int $qty = 1): array
    {
        $group ??= Uuid::v7();
        $slots = $this->slots($menuId);
        $out = [];
        foreach ($variants as $pos => $v) {
            $out[] = ['variant_id' => $v, 'quantity' => $qty, 'menu' => ['group' => $group, 'menu_id' => $menuId, 'slot_id' => $slots[$pos]]];
        }

        return $out;
    }

    // ================================================================ menuprijs verdelen

    public function testAllocateMatchesLargestRemainderAndKeepsTotal(): void
    {
        self::assertSame([600, 233, 200], MenuMath::allocate(1033, [900, 350, 300]));
        foreach ([[1200, [900, 350, 300]], [1100, [850, 350, 300]], [999, [1, 1, 1]], [0, [500, 500]], [700, [0, 0]], [5, [3, 3, 3, 3]]] as [$price, $bases]) {
            $parts = MenuMath::allocate($price, $bases);
            self::assertSame($price, array_sum($parts), "Som klopt voor $price");
            self::assertCount(count($bases), $parts);
        }
        self::assertSame([700, 0], MenuMath::allocate(700, [0, 0]), 'Alles gratis: alles op het eerste onderdeel');
        self::assertSame([334, 333, 333], MenuMath::allocate(1000, [1, 1, 1]), 'Gelijke resten: eerst het eerste onderdeel');
    }

    // ================================================================ menu's beheren

    public function testMenuValidationAndKioskRules(): void
    {
        $this->setUpShop();
        $o = $this->owner;
        $o->json('POST', '/api/v1/catalog/menus', ['name' => 'Te klein', 'category_id' => $this->ids['cat'], 'price_cents' => 500,
            'slots' => [['name' => 'Enkel', 'options' => [['variant_id' => $this->ids['burger']]]]]]);
        self::assertSame(422, $o->status(), 'Minstens twee onderdelen');
        $body = $o->json('POST', '/api/v1/catalog/menus', ['name' => 'Bier en burger', 'category_id' => $this->ids['cat'], 'price_cents' => 1000, 'on_kiosk' => true,
            'slots' => [['name' => 'Burger', 'options' => [['variant_id' => $this->ids['burger']]]], ['name' => 'Drank', 'options' => [['variant_id' => $this->ids['pils']]]]]]);
        self::assertSame(422, $o->status());
        self::assertStringContainsString('alcohol', (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        // Aan de kassa mag een menu met bier wel.
        $o->json('POST', '/api/v1/catalog/menus', ['name' => 'Bier en burger', 'category_id' => $this->ids['cat'], 'price_cents' => 1000,
            'slots' => [['name' => 'Burger', 'options' => [['variant_id' => $this->ids['burger']]]], ['name' => 'Drank', 'options' => [['variant_id' => $this->ids['pils']]]]]]);
        self::assertSame(201, $o->status());

        $id = $this->menu();
        $slotIds = $this->slots($id);
        // Bijwerken: vakken houden hun id (en dus hun vertaling); een vak minder wordt gewist.
        $o->json('PUT', "/api/v1/catalog/menus/$id", ['name' => 'Burgermenu', 'category_id' => $this->ids['cat'], 'price_cents' => 1250,
            'slots' => [['name' => 'Burger', 'options' => [['variant_id' => $this->ids['burger']]]], ['name' => 'Drank', 'options' => [['variant_id' => $this->ids['cola']]]]]]);
        self::assertSame(200, $o->status(), $o->last?->content());
        self::assertSame([0 => $slotIds[0], 1 => $slotIds[1]], $this->slots($id));
        $list = $o->json('GET', '/api/v1/catalog/menus')['data']['menus'];
        $m = array_values(array_filter($list, static fn (array $x): bool => $x['id'] === $id))[0];
        self::assertSame([1250, ['Burger', 'Drank']], [$m['price_cents'], array_column($m['slots'], 'name')]);

        // Kassa: menu's staan in de catalogus van het toestel.
        $pos = $this->register();
        $cat = $pos->json('GET', '/api/v1/catalog')['data'];
        self::assertContains('Burgermenu', array_column($cat['menus'], 'name'));
        // Archiveren: weg van de kassa; verwijderen kan zolang het nooit verkocht werd.
        $o->json('POST', "/api/v1/catalog/menus/$id/archive");
        self::assertNotContains('Burgermenu', array_column($pos->json('GET', '/api/v1/catalog')['data']['menus'], 'name'));
        $o->json('POST', "/api/v1/catalog/menus/$id/delete");
        self::assertSame(200, $o->status());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_menu_slots WHERE menu_id = ?', [$id])->fetchColumn());
    }

    // ================================================================ menu aan de kassa

    public function testMenuAtRegisterIsPricedByServerAndVoidedAsAWhole(): void
    {
        $this->setUpShop();
        $menu = $this->menu();
        $pos = $this->register();
        $uuid = Uuid::v7();
        // De kassa stuurt een prijs mee: online telt alleen de prijs van de server.
        $lines = $this->menuLines($menu, [$this->ids['veggie'], $this->ids['frieten'], $this->ids['milkshake']], null, 2);
        $lines[0]['charged_unit_cents'] = 1;
        $lines[] = ['variant_id' => $this->ids['cola'], 'quantity' => 1];
        $body = $pos->json('POST', "/api/v1/pos/orders/$uuid/sends", ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => $lines]);
        self::assertSame(201, $pos->status(), json_encode($body));
        $rows = $this->db->query('SELECT variant_id, quantity, unit_price_cents, price_source, menu_name FROM POS_order_lines ORDER BY id')->fetchAll();
        // 12,00 verdeeld over 9,50 / 3,50 / 4,50 (16,50): 6,91 / 2,55 / 3,27 (+0,50 en +1,00 meerprijs).
        $parts = MenuMath::allocate(1200, [950, 350, 450]);
        self::assertSame(1200, array_sum($parts));
        self::assertSame([$parts[0] + 50, $parts[1], $parts[2] + 100, 300], array_map(static fn (array $r): int => (int) $r['unit_price_cents'], $rows));
        self::assertSame(['menu', 'menu', 'menu', 'normal'], array_column($rows, 'price_source'));
        self::assertSame(['Burgermenu', 'Burgermenu', 'Burgermenu', null], array_column($rows, 'menu_name'));
        self::assertSame((1200 + 150) * 2 + 300, (int) $this->db->query('SELECT SUM(quantity * unit_price_cents) FROM POS_order_lines')->fetchColumn());

        // Eén onderdeel annuleren = het hele menu annuleren.
        $line = (int) $this->db->query("SELECT id FROM POS_order_lines WHERE price_source = 'menu' ORDER BY id LIMIT 1 OFFSET 1")->fetchColumn();
        $pos->json('POST', "/api/v1/pos/lines/$line/void", ['quantity' => 2, 'reason' => 'Verkeerd ingetikt']);
        self::assertSame(200, $pos->status(), $pos->last?->content());
        self::assertSame(3, (int) $this->db->query("SELECT COUNT(*) FROM POS_order_lines WHERE price_source = 'menu' AND voided_at IS NOT NULL")->fetchColumn());
        self::assertNull($this->db->query("SELECT voided_at FROM POS_order_lines WHERE price_source = 'normal'")->fetchColumn());
    }

    public function testInvalidMenuCombinationsAreRefused(): void
    {
        $this->setUpShop();
        $menu = $this->menu();
        $pos = $this->register();
        $send = function (array $lines) use ($pos): int {
            $pos->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => $lines]);

            return $pos->status();
        };
        self::assertSame(422, $send(array_slice($this->menuLines($menu, [$this->ids['burger'], $this->ids['frieten'], $this->ids['cola']]), 0, 2)), 'Onderdeel ontbreekt');
        self::assertSame(422, $send($this->menuLines($menu, [$this->ids['burger'], $this->ids['frieten'], $this->ids['pils']])), 'Product hoort niet bij het menu');
        $l = $this->menuLines($menu, [$this->ids['burger'], $this->ids['frieten'], $this->ids['cola']]);
        $l[2]['quantity'] = 2;
        self::assertSame(422, $send($l), 'Ongelijke aantallen');
        $l = $this->menuLines($menu, [$this->ids['burger'], $this->ids['frieten'], $this->ids['cola']]);
        $l[1]['menu']['slot_id'] = $l[0]['menu']['slot_id'];
        self::assertSame(422, $send($l), 'Twee keer hetzelfde onderdeel');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines')->fetchColumn());
        self::assertSame(201, $send($this->menuLines($menu, [$this->ids['burger'], $this->ids['frieten'], $this->ids['cola']])));
    }

    // ================================================================ kiosk: menu, suggesties, vertalingen

    public function testKioskMenuTakeAwayPriceSuggestionsAndTranslations(): void
    {
        $this->setUpShop();
        $menu = $this->menu(true);
        $kiosk = $this->kiosk();
        $id = $this->ids['device:Kiosk inkom'];
        $this->owner->json('PUT', '/api/v1/terminals/provider', ['type' => 'simulator']);
        $this->owner->json('PUT', "/api/v1/devices/$id/kiosk", ['pay' => 'qr', 'language' => 'fr']);
        self::assertSame(200, $this->owner->status(), $this->owner->last?->content());
        // Suggestie: bij een burger een cola voorstellen; een milkshake staat niet op de kiosk en valt weg.
        $this->owner->json('PUT', '/api/v1/catalog/products/' . $this->ids['p:Burger'] . '/suggestions', ['product_ids' => [$this->ids['p:Cola'], $this->ids['p:Milkshake']]]);
        self::assertSame(200, $this->owner->status());
        $this->owner->json('PUT', '/api/v1/catalog/products/' . $this->ids['p:Burger'] . '/suggestions', ['product_ids' => [$this->ids['p:Burger']]]);
        self::assertSame(422, $this->owner->status(), 'Niet zichzelf');
        // Vertalingen: Frans voor het menu en de burger; leeg = wissen.
        $tr = $this->owner->json('PUT', '/api/v1/catalog/translations', ['items' => [
            ['entity' => 'menu', 'id' => $menu, 'field' => 'name', 'language' => 'fr', 'text' => 'Menu burger'],
            ['entity' => 'product', 'id' => $this->ids['p:Burger'], 'field' => 'name', 'language' => 'fr', 'text' => 'Hamburger'],
            ['entity' => 'product', 'id' => $this->ids['p:Burger'], 'field' => 'name', 'language' => 'en', 'text' => 'Burger EN'],
        ]]);
        self::assertSame([200, 3], [$this->owner->status(), $tr['data']['saved'] ?? null], json_encode($tr));
        $this->owner->json('PUT', '/api/v1/catalog/translations', ['items' => [['entity' => 'product', 'id' => $this->ids['p:Burger'], 'field' => 'name', 'language' => 'en', 'text' => '']]]);
        $this->owner->json('PUT', '/api/v1/catalog/translations', ['items' => [['entity' => 'product', 'id' => 999999, 'field' => 'name', 'language' => 'fr', 'text' => 'x']]]);
        self::assertSame(422, $this->owner->status());
        $list = $this->owner->json('GET', '/api/v1/catalog/translations')['data']['items'];
        $burger = array_values(array_filter($list, fn (array $r): bool => $r['entity'] === 'product' && $r['id'] === $this->ids['p:Burger'] && $r['field'] === 'name'))[0];
        self::assertSame(['Burger', 'Hamburger', null, true], [$burger['nl'], $burger['fr'], $burger['en'], $burger['on_kiosk']]);

        $state = $kiosk->json('GET', '/api/v1/kiosk')['data'];
        self::assertSame([true, ['qr'], 'fr'], [$state['open'], $state['payment_methods'], $state['language']]);
        $c = $state['catalog'];
        self::assertSame(['Burgermenu'], array_column($c['menus'], 'name'));
        self::assertSame('Menu burger', $c['translations']['menu'][$menu]['fr']['name']);
        self::assertSame('Hamburger', $c['translations']['product'][$this->ids['p:Burger']]['fr']['name']);
        self::assertArrayNotHasKey('en', $c['translations']['product'][$this->ids['p:Burger']]);
        self::assertSame([$this->ids['p:Cola']], $c['suggestions'][$this->ids['p:Burger']]);
        // Frieten (alleen in het menu) zit in de kaart als menuonderdeel, niet als los product.
        $frieten = array_values(array_filter($c['products'], fn (array $p): bool => $p['id'] === $this->ids['p:Frieten']))[0];
        self::assertTrue($frieten['menu_only']);
        // Een milkshake staat niet op de kiosk maar wel in het menu: als onderdeel kan het.
        self::assertContains($this->ids['p:Milkshake'], array_column($c['products'], 'id'));

        // Kaart staat uit op deze kiosk: geweigerd.
        $this->kioskOrder($kiosk, $this->menuLines($menu, [$this->ids['burger'], $this->ids['frieten'], $this->ids['cola']]), 'card');
        self::assertSame(422, $kiosk->status());
        // Frieten los (zonder menu) mag niet.
        $this->kioskOrder($kiosk, [['variant_id' => $this->ids['frieten'], 'quantity' => 1]], 'qr');
        self::assertSame(422, $kiosk->status());
        // Menu meenemen: 11,00 + 1,00 meerprijs milkshake.
        $uuid = Uuid::v7();
        $o = $this->kioskOrder($kiosk, $this->menuLines($menu, [$this->ids['burger'], $this->ids['frieten'], $this->ids['milkshake']]), 'qr', 'take_away', $uuid);
        self::assertSame(201, $kiosk->status(), json_encode($o));
        self::assertSame([1200, 'qr'], [$o['data']['total_cents'], $o['data']['method']]);
        self::assertStringStartsWith('data:image/', (string) $o['data']['qr']);
        $this->clock->advance(5); // oefen-QR: betaald na 4 s
        $done = $kiosk->json('GET', "/api/v1/kiosk/orders/$uuid")['data'];
        self::assertSame('completed', $done['status'], json_encode($done));
        self::assertNull($done['qr'] ?? null, 'Geen QR meer na betaling');
        self::assertSame(1200, (int) $this->db->query('SELECT total_cents FROM POS_tickets')->fetchColumn());
        self::assertSame(3, (int) $this->db->query("SELECT COUNT(*) FROM POS_order_lines WHERE price_source = 'menu'")->fetchColumn());
        $tp = $this->db->query('SELECT channel, terminal_id, provider, status FROM POS_terminal_payments')->fetch();
        self::assertSame(['qr', null, 'simulator', 'succeeded'], [$tp['channel'], $tp['terminal_id'], $tp['provider'], $tp['status']]);

        // Een menu met alcohol dat toch op de kiosk staat (rechtstreeks in de databank): niet zichtbaar, niet te bestellen.
        $this->db->query('INSERT INTO POS_menu_slot_options (organization_id, slot_id, variant_id, extra_cents, position) VALUES (?, ?, ?, 0, 9)', [$this->o['org'], $this->slots($menu)[2], $this->ids['pils']]);
        $this->db->query('UPDATE POS_organizations SET catalog_version = catalog_version + 1');
        self::assertSame([], $kiosk->json('GET', '/api/v1/kiosk')['data']['catalog']['menus']);
    }

    // ================================================================ QR via Mollie

    public function testQrWithMollieKeyNextToSimulatorTerminalWebhookAndRefund(): void
    {
        $this->appConfig = ['app.url' => 'https://pos.example.test'];
        $this->setUpShop();
        $kiosk = $this->kiosk();
        $id = $this->ids['device:Kiosk inkom'];
        $o = $this->owner;
        // Kaart- en QR-betaling: zonder terminal en zonder QR-sleutel gesloten.
        self::assertSame('no_terminal', $kiosk->json('GET', '/api/v1/kiosk')['data']['closed_reason']);
        // Een kaartterminal (SumUp) als actieve aanbieder, en een Mollie-sleutel enkel voor QR.
        $o->json('PUT', '/api/v1/terminals/provider', ['type' => 'sumup', 'merchant_code' => 'mc123', 'api_key' => $this->sumup->apiKey]);
        $o->json('PUT', '/api/v1/terminals/qr-key', ['api_key' => 'geen-sleutel']);
        self::assertSame(422, $o->status());
        $o->json('PUT', '/api/v1/terminals/qr-key', ['api_key' => $this->mollie->apiKey]);
        self::assertSame(200, $o->status(), $o->last?->content());
        $settings = $o->json('GET', '/api/v1/terminals?location_id=' . $this->o['location'])['data'];
        self::assertSame([true, true], [$settings['qr']['available'], $settings['qr']['mollie_key_set']]);
        self::assertStringNotContainsString($this->mollie->apiKey, (string) $o->last?->content(), 'Sleutel nooit terug naar de browser');
        $this->owner->json('PUT', "/api/v1/devices/$id/kiosk", ['pay' => 'both']);
        $state = $kiosk->json('GET', '/api/v1/kiosk')['data'];
        self::assertSame([true, ['qr']], [$state['open'], $state['payment_methods']], 'Geen terminal toegewezen: alleen QR');

        $uuid = Uuid::v7();
        $order = $this->kioskOrder($kiosk, [['variant_id' => $this->ids['burger'], 'quantity' => 1]], 'qr', 'eat_in', $uuid);
        self::assertSame(201, $kiosk->status(), json_encode($order));
        $req = array_values(array_filter($this->mollie->requests, static fn (array $r): bool => $r['method'] === 'POST' && $r['path'] === 'payments'))[0];
        self::assertSame(['bancontact', '9.00', 'https://pos.example.test/betaald'], [$req['body']['method'], $req['body']['amount']['value'], $req['body']['redirectUrl']]);
        self::assertArrayHasKey('Idempotency-Key', $req['headers']);
        self::assertStringStartsWith('data:image/', (string) $order['data']['qr']);
        $mollieId = array_key_first($this->mollie->payments);

        // Webhook (vervalste aanvraag eerst): de server vraagt de status zelf op bij Mollie.
        $stranger = $this->client('203.0.113.7');
        $stranger->json('POST', '/api/v1/webhooks/mollie/' . str_repeat('x', 43), ['id' => $mollieId], false);
        self::assertSame('pending', $this->db->query('SELECT status FROM POS_terminal_payments')->fetchColumn());
        $this->mollie->pay($mollieId);
        $hook = substr((string) $req['body']['webhookUrl'], strlen('https://pos.example.test'));
        $stranger->json('POST', $hook, ['id' => $mollieId], false);
        self::assertSame(200, $stranger->status(), $stranger->last?->content());
        self::assertSame('succeeded', $this->db->query('SELECT status FROM POS_terminal_payments')->fetchColumn());
        $done = $kiosk->json('GET', "/api/v1/kiosk/orders/$uuid")['data'];
        self::assertSame('completed', $done['status'], json_encode($done));

        // Terugbetalen aan de kassa: via Mollie (de aanbieder van de betaling), niet via SumUp.
        $pos = $this->register();
        $ticket = (int) $this->db->query('SELECT id FROM POS_tickets')->fetchColumn();
        $credit = $pos->json('POST', "/api/v1/pos/tickets/$ticket/refund", ['ticket_uuid' => Uuid::v7(), 'method' => 'card', 'via_terminal' => true, 'reason' => 'Klacht klant',
            'lines' => [['ticket_line_id' => (int) $this->db->query('SELECT id FROM POS_ticket_lines')->fetchColumn(), 'quantity' => 1]]]);
        self::assertSame(201, $pos->status(), json_encode($credit));
        self::assertSame([['payment' => $mollieId, 'amount' => '9.00']], $this->mollie->refunds);
        $r = $this->db->query("SELECT channel, provider, terminal_id FROM POS_terminal_payments WHERE kind = 'refund'")->fetch();
        self::assertSame(['qr', 'mollie', null], [$r['channel'], $r['provider'], $r['terminal_id']]);
    }

    public function testQrTimesOutAndCancelsWhenCustomerWalksAway(): void
    {
        $this->setUpShop();
        $kiosk = $this->kiosk();
        $this->owner->json('PUT', '/api/v1/terminals/qr-key', ['api_key' => $this->mollie->apiKey]);
        self::assertSame(200, $this->owner->status(), $this->owner->last?->content());
        // Zonder https-adres (APP_URL) kan Mollie de klant niet terugsturen: geen QR.
        self::assertSame('no_terminal', $kiosk->json('GET', '/api/v1/kiosk')['data']['closed_reason']);
        $this->appConfig = ['app.url' => 'https://pos.example.test'];
        $kiosk = $this->kiosk('Kiosk terras');
        $uuid = Uuid::v7();
        $this->kioskOrder($kiosk, [['variant_id' => $this->ids['cola'], 'quantity' => 1]], 'qr', 'eat_in', $uuid);
        self::assertSame(201, $kiosk->status(), $kiosk->last?->content());
        $c = $kiosk->json('POST', "/api/v1/kiosk/orders/$uuid/cancel")['data'];
        self::assertContains($c['status'], ['cancelled', 'paying']);
        $this->clock->advance(5);
        self::assertSame('cancelled', $kiosk->json('GET', "/api/v1/kiosk/orders/$uuid")['data']['status']);
        self::assertSame('canceled', array_values($this->mollie->payments)[0]['status'], 'Ook bij Mollie geannuleerd');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders')->fetchColumn());
    }
}
