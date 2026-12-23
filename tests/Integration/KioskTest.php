<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use App\Modules\Kiosk\KioskService;
use Tests\Support\TestClient;

/**
 * Sprint 25: kiosk (zelf bestellen en betalen). Eerst betaald, dan pas naar de keuken; de server
 * rekent; nooit alcohol; idempotent afwerken (ook via cron); aanrekening per kiosk.
 */
final class KioskTest extends ApiTestCase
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
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Kaart'])['data']['id'];
        $product = function (string $name, int $price, array $extra = [], ?int $takeAway = null) use ($cat, $areas): int {
            $body = $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Keuken'], 'name' => $name,
                'tax_label_eat_in' => 'B', 'tax_label_take_away' => 'C', 'variants' => [['price_cents' => $price, 'take_away_price_cents' => $takeAway]]] + $extra);
            self::assertSame(201, $this->owner->status(), json_encode($body));

            return (int) $this->db->query('SELECT id FROM POS_product_variants WHERE product_id = ?', [$body['data']['id']])->fetchColumn();
        };
        $this->ids['croque'] = $product('Croque', 650, ['on_kiosk' => true], 600);
        $this->ids['cola'] = $product('Cola', 300, ['on_kiosk' => true]);
        $this->ids['secret'] = $product('Taart', 400); // niet op de kiosk
        $this->ids['pils'] = $product('Pils', 350, ['contains_alcohol' => true]);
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

    private function simulator(string $deviceName = 'Kiosk inkom'): void
    {
        $this->owner->json('PUT', '/api/v1/terminals/provider', ['type' => 'simulator']);
        $t = $this->owner->json('POST', '/api/v1/terminals', ['location_id' => $this->o['location'], 'name' => 'Oefenterminal ' . $deviceName])['data'];
        $this->owner->json('PUT', '/api/v1/terminals/assign', ['device_id' => $this->ids['device:' . $deviceName], 'terminal_id' => $t['id']]);
        self::assertSame(200, $this->owner->status());
    }

    /** @return array<string, mixed> */
    private function order(TestClient $kiosk, array $lines, string $mode = 'take_away', ?string $uuid = null): array
    {
        return $kiosk->json('POST', '/api/v1/kiosk/orders', ['uuid' => $uuid ?? Uuid::v7(), 'service_mode' => $mode, 'lines' => $lines]);
    }

    public function testKioskIsTechnicalUserNotInTeamAndCannotLogInStaff(): void
    {
        $this->setUpShop();
        $kiosk = $this->kiosk();
        $user = $this->db->query('SELECT u.* FROM POS_users u JOIN POS_devices d ON d.kiosk_user_id = u.id WHERE d.id = ?', [$this->ids['device:Kiosk inkom']])->fetch();
        self::assertSame(['Kiosk Kiosk inkom', 1, null, null, null], [$user['display_name'], (int) $user['is_system'], $user['pin_hash'], $user['password_hash'], $user['email']]);
        $team = array_column($this->owner->json('GET', '/api/v1/users')['data']['users'], 'display_name');
        self::assertNotContains('Kiosk Kiosk inkom', $team, 'Technische medewerker niet in Team');
        $this->owner->json('PUT', '/api/v1/users/' . $user['id'] . '/pin', ['pin' => '4826']);
        self::assertSame(404, $this->owner->status(), 'Geen PIN voor de technische medewerker');
        self::assertSame([], $kiosk->json('GET', '/api/v1/device/staff')['data']['tiles'] ?? [], 'Geen naamtegels op een kiosk');

        // Zonder terminal: gesloten, met de reden.
        $state = $kiosk->json('GET', '/api/v1/kiosk')['data'];
        self::assertSame([false, 'no_terminal'], [$state['open'], $state['closed_reason']]);
        // Een kassa mag de kiosk-API niet gebruiken.
        $data = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Kassa', 'type' => 'pos'])['data'];
        $pos = $this->client('192.0.2.99');
        $pos->json('POST', '/api/v1/device/pair', ['code' => $data['pairing_code']]);
        $pos->json('GET', '/api/v1/kiosk');
        self::assertSame(403, $pos->status());
    }

    public function testMenuOnlyShowsKioskProductsAndNeverAlcohol(): void
    {
        $this->setUpShop();
        $kiosk = $this->kiosk();
        $this->simulator();
        // Alcohol en "op de kiosk" samen: geweigerd.
        $pilsProduct = (int) $this->db->query('SELECT product_id FROM POS_product_variants WHERE id = ?', [$this->ids['pils']])->fetchColumn();
        $cat = (int) $this->db->query('SELECT category_id FROM POS_products WHERE id = ?', [$pilsProduct])->fetchColumn();
        $this->owner->json('PUT', "/api/v1/catalog/products/$pilsProduct", ['category_id' => $cat, 'name' => 'Pils', 'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A',
            'variants' => [['id' => $this->ids['pils'], 'price_cents' => 350]], 'on_kiosk' => true, 'contains_alcohol' => true]);
        self::assertSame(422, $this->owner->status());
        // Ook als iemand het rechtstreeks in de databank zet: niet op de kaart en niet te bestellen.
        $this->db->query('UPDATE POS_products SET on_kiosk = 1 WHERE id = ?', [$pilsProduct]);
        $this->db->query('UPDATE POS_organizations SET catalog_version = catalog_version + 1');

        $state = $kiosk->json('GET', '/api/v1/kiosk')['data'];
        self::assertTrue($state['open']);
        self::assertSame(['Cola', 'Croque'], array_column($state['catalog']['products'], 'name'));
        $body = $this->order($kiosk, [['variant_id' => $this->ids['pils'], 'quantity' => 1]]);
        self::assertSame(422, $kiosk->status());
        self::assertStringContainsString('niet te koop aan de kiosk', (string) json_encode($body, JSON_UNESCAPED_UNICODE));
        $this->order($kiosk, [['variant_id' => $this->ids['secret'], 'quantity' => 1]]);
        self::assertSame(422, $kiosk->status(), 'Product zonder "op de kiosk"');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_kiosk_orders')->fetchColumn());
    }

    public function testPaidFirstThenKitchenAndTicketWithPickupNumber(): void
    {
        $this->setUpShop();
        $kiosk = $this->kiosk();
        $this->simulator();
        $uuid = Uuid::v7();
        // Meenemen: meeneemprijs (6,00) en btw-label C; de prijs van de kiosk zelf telt niet.
        $o = $this->order($kiosk, [['variant_id' => $this->ids['croque'], 'quantity' => 2, 'price_cents' => 1], ['variant_id' => $this->ids['cola'], 'quantity' => 1]], 'take_away', $uuid);
        self::assertSame(201, $kiosk->status(), json_encode($o));
        self::assertSame(['paying', 1500], [$o['data']['status'], $o['data']['total_cents']]);
        // Nog niet betaald: niets naar de keuken.
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders')->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_sends')->fetchColumn());
        // Dubbele tik: zelfde bestelling, geen tweede betaling.
        $this->order($kiosk, [['variant_id' => $this->ids['croque'], 'quantity' => 2]], 'take_away', $uuid);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_terminal_payments')->fetchColumn());

        $this->clock->advance(5); // oefenterminal: geslaagd na 4 s
        $done = $kiosk->json('GET', "/api/v1/kiosk/orders/$uuid")['data'];
        self::assertSame('completed', $done['status'], json_encode($done));
        self::assertSame(1, $done['order_number']);
        $order = $this->db->query('SELECT * FROM POS_orders')->fetch();
        self::assertSame(['take_away', 'take_away', 'Kiosk', 'closed'], [$order['order_type'], $order['service_mode'], $order['label'], $order['status']]);
        $ticket = $this->db->query('SELECT * FROM POS_tickets')->fetch();
        self::assertSame(1500, (int) $ticket['total_cents']);
        self::assertNull($ticket['cash_session_id'], 'Geen kassalade op een kiosk');
        $tp = $this->db->query('SELECT ticket_id, status FROM POS_terminal_payments')->fetch();
        self::assertSame([(int) $ticket['id'], 'succeeded'], [(int) $tp['ticket_id'], $tp['status']]);
        self::assertSame(['C'], array_values(array_unique($this->db->query('SELECT tax_label FROM POS_ticket_lines')->fetchAll(\PDO::FETCH_COLUMN))));
        self::assertSame('Kiosk Kiosk inkom', $this->db->query('SELECT u.display_name FROM POS_tickets t JOIN POS_users u ON u.id = t.issued_by_user_id')->fetchColumn());

        // Opnieuw opvragen of cron: niets dubbel.
        $kiosk->json('GET', "/api/v1/kiosk/orders/$uuid");
        $this->service()->housekeeping();
        self::assertSame([1, 1], [(int) $this->db->query('SELECT COUNT(*) FROM POS_orders')->fetchColumn(), (int) $this->db->query('SELECT COUNT(*) FROM POS_tickets')->fetchColumn()]);
    }

    public function testDeclinedPaymentSendsNothingAndCronCompletesWhenKioskDisappears(): void
    {
        $this->setUpShop();
        $kiosk = $this->kiosk();
        $this->simulator();
        // Een bedrag dat op ,13 eindigt, weigert de oefenterminal.
        $this->db->query('UPDATE POS_product_variants SET price_cents = 1213 WHERE id = ?', [$this->ids['cola']]);
        $this->db->query('UPDATE POS_organizations SET catalog_version = catalog_version + 1');
        $bad = Uuid::v7();
        $this->order($kiosk, [['variant_id' => $this->ids['cola'], 'quantity' => 1]], 'eat_in', $bad);
        self::assertSame(201, $kiosk->status());
        $this->clock->advance(5);
        self::assertSame('cancelled', $kiosk->json('GET', "/api/v1/kiosk/orders/$bad")['data']['status']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders')->fetchColumn(), 'Niet betaald = niet naar de keuken');

        // Betaald, maar de kiosk vraagt niet meer op (stroom weg): cron werkt af.
        $ok = Uuid::v7();
        $this->order($kiosk, [['variant_id' => $this->ids['croque'], 'quantity' => 1]], 'eat_in', $ok);
        $this->clock->advance(40);
        self::assertSame(1, $this->service()->housekeeping());
        $row = $this->db->query('SELECT status, order_number FROM POS_kiosk_orders WHERE uuid = ?', [Uuid::toBinary($ok)])->fetch();
        self::assertSame(['completed', 1], [$row['status'], (int) $row['order_number']]);
        self::assertSame('counter', $this->db->query('SELECT order_type FROM POS_orders')->fetchColumn(), 'Hier opeten = toog');
        self::assertSame(650, (int) $this->db->query('SELECT total_cents FROM POS_tickets')->fetchColumn());
    }

    public function testClosedMaxAmountAndCancelByCustomer(): void
    {
        $this->setUpShop();
        $kiosk = $this->kiosk();
        $this->simulator();
        $id = $this->ids['device:Kiosk inkom'];
        $this->owner->json('PUT', "/api/v1/devices/$id/kiosk", ['max_cents' => 1000]);
        self::assertSame(200, $this->owner->status());
        $body = $this->order($kiosk, [['variant_id' => $this->ids['croque'], 'quantity' => 2]]);
        self::assertSame(422, $kiosk->status());
        self::assertStringContainsString('maximum', (string) json_encode($body));

        $uuid = Uuid::v7();
        $this->order($kiosk, [['variant_id' => $this->ids['cola'], 'quantity' => 1]], 'eat_in', $uuid);
        self::assertSame(201, $kiosk->status());
        $c = $kiosk->json('POST', "/api/v1/kiosk/orders/$uuid/cancel")['data'];
        self::assertContains($c['status'], ['cancelled', 'paying']);
        $this->clock->advance(5);
        self::assertSame('cancelled', $kiosk->json('GET', "/api/v1/kiosk/orders/$uuid")['data']['status']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders')->fetchColumn());

        $this->owner->json('PUT', "/api/v1/devices/$id/kiosk", ['closed' => true]);
        self::assertSame('closed', $kiosk->json('GET', '/api/v1/kiosk')['data']['closed_reason']);
        $this->order($kiosk, [['variant_id' => $this->ids['cola'], 'quantity' => 1]]);
        self::assertSame(409, $kiosk->status());
    }

    public function testBillingPerKiosk(): void
    {
        $this->setUpShop();
        $before = $this->owner->json('GET', '/api/v1/billing')['data'];
        $this->kiosk('Kiosk 1');
        $this->kiosk('Kiosk 2');
        $after = $this->owner->json('GET', '/api/v1/billing')['data'];
        self::assertSame($before['monthly_cents'] + 3000, $after['monthly_cents']);
        self::assertContains('Module Kiosk × 2 kiosken', array_column($after['parts'], 'description'));
        self::assertSame(2, $after['modules']['kiosk']['count']);
        // Verwijderen: weg uit de prijs. Gekoppeld = gebruikt: verborgen, de technische medewerker blijft (historiek).
        $this->owner->json('POST', '/api/v1/devices/' . $this->ids['device:Kiosk 2'] . '/delete');
        self::assertSame($before['monthly_cents'] + 1500, $this->owner->json('GET', '/api/v1/billing')['data']['monthly_cents']);
        // Nooit gekoppeld: echt gewist, technische medewerker mee weg.
        $created = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Kiosk 3', 'type' => 'kiosk'])['data'];
        self::assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM POS_users WHERE is_system = 1')->fetchColumn());
        self::assertSame('deleted', $this->owner->json('POST', '/api/v1/devices/' . $created['device_id'] . '/delete')['data']['result']);
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM POS_users WHERE is_system = 1')->fetchColumn());
    }

    public function testDerivedUuidsAreStableAndValid(): void
    {
        $u = Uuid::v7();
        self::assertSame(KioskService::derive($u, 'order'), KioskService::derive(strtoupper($u), 'order'));
        self::assertNotSame(KioskService::derive($u, 'order'), KioskService::derive($u, 'ticket'));
        self::assertTrue(Uuid::isValid(KioskService::derive($u, 'batch')));
    }

    private function service(): KioskService
    {
        return $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(KioskService::class);
    }
}
