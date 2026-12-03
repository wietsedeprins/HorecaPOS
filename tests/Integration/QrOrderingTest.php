<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 14 (S1–S7): bestellen via de QR-code op de tafel (betalende module).
 */
final class QrOrderingTest extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;
    /** @var array<string, int> */
    private array $ids = [];

    private function setUpCafe(string $name = 'Café QR', string $email = 'eigenaar@example.test'): void
    {
        $this->appConfig = ['saas.mollie_api_key' => $this->mollie->apiKey, 'app.url' => 'https://app.example.test'];
        $this->o = $this->bootstrapOrganization($name, $email);
        $this->owner = $this->login($email);
        $o = $this->owner;
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt']);
        $o->json('PUT', '/api/v1/club/settings?location_id=' . $this->o['location'], ['token_value_cents' => 100]);
        $this->db->query('UPDATE POS_organizations SET feature_tokens = 1 WHERE id = ?', [$this->o['org']]);
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$this->o['org']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $cat = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Bar'], 'name' => 'Pils', 'description' => 'Vers getapt', 'variants' => [['price_cents' => 250]]]);
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Bar'], 'name' => 'Cola', 'variants' => [['price_cents' => 220]]]);
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'name' => 'Drankkaart', 'is_token_card' => true, 'variants' => [['price_cents' => 2000]]]);
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'name' => 'Personeelsbier', 'on_qr_menu' => false, 'variants' => [['price_cents' => 100]]]);
        $grp = $o->json('POST', '/api/v1/catalog/modifier-groups', ['name' => 'Bakwijze', 'min_select' => 1, 'max_select' => 1, 'modifiers' => [['name' => 'Saignant', 'price_delta_cents' => 0]]])['data']['id'] ?? null;
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Keuken'], 'name' => 'Steak', 'modifier_group_ids' => array_filter([$grp]), 'variants' => [['price_cents' => 2400]]]);
        foreach ($this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$this->o['org']])->fetchAll(\PDO::FETCH_KEY_PAIR) as $n => $id) {
            $this->ids[strtolower((string) $n)] = (int) $id;
        }
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $o->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 3]);
        foreach ($this->db->query('SELECT name, id FROM POS_tables WHERE location_id = ?', [$this->o['location']])->fetchAll(\PDO::FETCH_KEY_PAIR) as $n => $id) {
            $this->ids['t' . $n] = (int) $id;
        }
        $this->ids['manager'] = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Mia', null, '593712');
    }

    private function device(string $ip = '192.0.2.150'): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client($ip);
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['manager'], 'pin' => '593712']);

        return $d;
    }

    /** @return array<string, string> tafelnaam => code */
    private function codes(): array
    {
        $cards = $this->owner->json('POST', '/api/v1/qr/cards?location_id=' . $this->o['location'])['data'];
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        $out = [];
        foreach ($cards['cards'] as $c) {
            self::assertStringStartsWith('https://app.example.test/t/T', $c['url']);
            self::assertStringStartsWith('data:image/', $c['qr']);
            $out[$c['table']] = substr($c['url'], strlen('https://app.example.test/t/'));
        }

        return $out;
    }

    /** @param array<string, int> $items @return array<string, mixed> */
    private function place(TestClient $guest, string $code, array $items, array $extra = []): array
    {
        $lines = [];
        foreach ($items as $n => $q) {
            $lines[] = ['variant_id' => $this->ids[$n], 'quantity' => $q];
        }

        return $guest->json('POST', "/api/v1/guest/$code/orders", ['lines' => $lines] + $extra, false);
    }

    /** Sprint 18 (B2): 10 per uur per tafel en IP-adres, 60 per uur per IP-adres (wifi van het café). */
    public function testQrLimitsPerTableAndIpAndPerIp(): void
    {
        $this->setUpCafe();
        $codes = $this->codes();
        $this->owner->json('PUT', '/api/v1/qr/settings?location_id=' . $this->o['location'], ['enabled' => true, 'requires_confirmation' => true]);
        $d = $this->device();
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $wifi = $this->client('203.0.113.77');
        for ($i = 1; $i <= 10; $i++) {
            $this->place($wifi, $codes['1'], ['pils' => 1]);
            self::assertSame(201, $wifi->status(), "Bestelling $i: " . $wifi->last->content());
            $this->clock->advance(31);
        }
        $this->place($wifi, $codes['1'], ['pils' => 1]);
        self::assertSame(429, $wifi->status(), 'Elfde bestelling van hetzelfde toestel aan dezelfde tafel binnen het uur');
        // Andere gasten op dezelfde wifi aan een andere tafel: niet geblokkeerd (vroeger wel, na 10 per IP-adres).
        $this->place($wifi, $codes['2'], ['cola' => 1]);
        self::assertSame(201, $wifi->status(), $wifi->last->content());
        self::assertSame(60, \App\Modules\Qr\QrService::MAX_PER_IP_HOUR);
    }

    public function testGuestOrdersAndStaffAcceptsOrRejects(): void
    {
        $this->setUpCafe();
        $admin = $this->owner->json('GET', '/api/v1/qr?location_id=' . $this->o['location'])['data'];
        self::assertSame([true, true, false, true, true, 15000], [$admin['module']['active'], $admin['module']['complimentary'], $admin['settings']['enabled'],
            $admin['settings']['requires_confirmation'], $admin['settings']['only_when_open'], $admin['settings']['max_amount_cents']], 'Gratis vereniging: module gratis; QR staat standaard uit');
        $codes = $this->codes();
        self::assertSame([1, 2, 3], array_keys($codes));
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_tables WHERE qr_token_hash IS NULL')->fetchColumn());
        // De code zelf staat nergens leesbaar (een versleutelde waarde kan toevallig met 'T' beginnen).
        $stored = implode('|', $this->db->query('SELECT CONCAT(qr_token_encrypted, qr_token_hash) FROM POS_tables')->fetchAll(\PDO::FETCH_COLUMN));
        foreach ($codes as $c) {
            self::assertStringNotContainsString($c, $stored, 'Code alleen versleuteld bewaard');
        }

        $guest = $this->client('203.0.113.50');
        $menu = $guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/menu', [], false)['data'];
        self::assertSame([false, 'Tafel', '1'], [$menu['available'], 'Tafel', $menu['table']], 'QR staat uit');
        self::assertSame([], $menu['products']);
        self::assertSame([], $guest->cookies, 'Geen cookies voor de gast');

        $this->owner->json('PUT', '/api/v1/qr/settings?location_id=' . $this->o['location'], ['enabled' => true]);
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        $menu = $guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/menu', [], false)['data'];
        self::assertFalse($menu['available'], 'Geen kassa open');
        self::assertStringContainsString('gesloten', (string) $menu['message']);
        $d = $this->device();
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $menu = $guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/menu', [], false)['data'];
        self::assertTrue($menu['available']);
        $names = array_column($menu['products'], 'name');
        sort($names);
        self::assertSame(['Cola', 'Pils'], $names, 'Geen drankkaart, niet aangevinkt product of product met verplichte keuze');
        self::assertSame('Vers getapt', array_column($menu['products'], 'description', 'name')['Pils']);

        // Bestellen: 2 pils en 1 cola met een opmerking.
        $g = $this->place($guest, $codes['1'], ['pils' => 2, 'cola' => 1], ['note' => 'aan het raam'])['data'];
        self::assertSame(201, $guest->status(), $guest->last->content());
        self::assertSame(['pending', 720], [$g['status'], $g['total_cents']]);
        // Een halve minuut wachten per tafel.
        $this->place($guest, $codes['1'], ['pils' => 1]);
        self::assertSame(429, $guest->status());
        // Geen drankkaart en niets buiten het menu; maximum 20 stuks; maximumbedrag.
        $this->place($guest, $codes['2'], ['drankkaart' => 1]);
        self::assertSame(422, $guest->status());
        $this->place($guest, $codes['2'], ['steak' => 1]);
        self::assertSame(422, $guest->status(), 'Verplichte keuze: niet via QR');
        $this->place($guest, $codes['2'], ['pils' => 21]);
        self::assertSame(422, $guest->status());
        $this->owner->json('PUT', '/api/v1/qr/settings?location_id=' . $this->o['location'], ['max_amount_cents' => 1000]);
        $this->place($guest, $codes['2'], ['pils' => 5]);
        self::assertSame(422, $guest->status(), 'Boven het maximumbedrag');
        $this->owner->json('PUT', '/api/v1/qr/settings?location_id=' . $this->o['location'], ['max_amount_cents' => 15000]);

        // De kassa ziet de bestelling en aanvaardt: regels op tafel 1 en naar de bar.
        $list = $d->json('GET', '/api/v1/pos/guest-orders')['data'];
        self::assertSame([true, 1], [$list['enabled'], $list['pending']]);
        $pending = $list['orders'][0];
        self::assertSame(['1', 'aan het raam', 720], [$pending['table']['name'], $pending['note'], $pending['total_cents']]);
        $order = $d->json('POST', '/api/v1/pos/guest-orders/' . $pending['id'] . '/accept')['data'];
        self::assertSame(200, $d->status(), $d->last->content());
        self::assertSame(['1', 'A', 720, 'aan het raam'], [$order['table']['name'], $order['table']['part'], $order['total_cents'], $order['note']]);
        $d->json('POST', '/api/v1/pos/guest-orders/' . $pending['id'] . '/accept');
        self::assertSame(409, $d->status(), 'Al behandeld');
        $st = $guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/orders/' . $g['id'], [], false)['data'];
        self::assertSame('accepted', $st['status']);
        foreach ($order['sends'] as $s) {
            $d->json('POST', '/api/v1/pos/sends/' . $s['id'] . '/status', ['status' => 'ready']);
        }
        self::assertSame('ready', $guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/orders/' . $g['id'], [], false)['data']['status'], 'Bar meldt klaar');
        $bill = $guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/menu', [], false)['data']['bill'];
        self::assertSame(720, $bill['total_cents'], 'De gast ziet wat de tafel al bestelde');
        self::assertContains('qr.order_accepted', $this->auditActions($this->o['org']));

        // Weigeren met een reden die de gast ziet.
        $g2 = $this->place($guest, $codes['2'], ['cola' => 1])['data'];
        $id2 = $d->json('GET', '/api/v1/pos/guest-orders')['data']['orders'][0]['id'];
        $d->json('POST', "/api/v1/pos/guest-orders/$id2/reject", ['reason' => 'Cola is op']);
        self::assertSame(200, $d->status(), $d->last->content());
        $st = $guest->json('GET', '/api/v1/guest/' . $codes['2'] . '/orders/' . $g2['id'], [], false)['data'];
        self::assertSame(['rejected', 'Cola is op'], [$st['status'], $st['reason']]);
        // De status van een andere tafel opvragen gaat niet.
        $guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/orders/' . $g2['id'], [], false);
        self::assertSame(404, $guest->status());

        // Gesplitste tafel: de kassa moet kiezen.
        $d->json('POST', '/api/v1/pos/orders/' . $order['uuid'] . '/split', ['new_uuid' => Uuid::v7(), 'line_ids' => []]);
        $this->clock->advance(31);
        $this->place($guest, $codes['1'], ['pils' => 1]);
        $id3 = $d->json('GET', '/api/v1/pos/guest-orders')['data']['orders'][0]['id'];
        $d->json('POST', "/api/v1/pos/guest-orders/$id3/accept");
        self::assertSame([409, 'choose_part'], [$d->status(), json_decode((string) $d->last->content(), true)['error']['code'] ?? null]);
        $b = $d->json('POST', "/api/v1/pos/guest-orders/$id3/accept", ['table_part' => 'B'])['data'];
        self::assertSame(['B', 250], [$b['table']['part'], $b['total_cents']]);

        // Vervallen na 30 minuten zonder bevestiging.
        $this->clock->advance(31);
        $this->place($guest, $codes['3'], ['pils' => 1]);
        $this->db->query("UPDATE POS_guest_orders SET created_at = '2026-11-11 11:00:00' WHERE status = 'pending'"); // 31+ minuten geleden
        $list = $d->json('GET', '/api/v1/pos/guest-orders')['data'] ?? null;
        self::assertSame(200, $d->status(), $d->last->content());
        self::assertSame(0, $list['pending']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM POS_guest_orders WHERE status = 'expired'")->fetchColumn());
    }

    public function testWithoutConfirmationTheTillAcceptsByItself(): void
    {
        $this->setUpCafe();
        $codes = $this->codes();
        $this->owner->json('PUT', '/api/v1/qr/settings?location_id=' . $this->o['location'], ['enabled' => true, 'requires_confirmation' => false, 'only_when_open' => false]);
        $guest = $this->client('203.0.113.51');
        $g = $this->place($guest, $codes['2'], ['pils' => 1])['data'];
        self::assertSame(201, $guest->status(), $guest->last->content());
        $d = $this->device();
        $list = $d->json('GET', '/api/v1/pos/guest-orders')['data'];
        self::assertSame([0, 1], [$list['pending'], count($list['auto_accepted'])]);
        self::assertSame('accepted', $guest->json('GET', '/api/v1/guest/' . $codes['2'] . '/orders/' . $g['id'], [], false)['data']['status']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM POS_orders WHERE table_id = ? AND status = 'open'", [$this->ids['t2']])->fetchColumn());
    }

    public function testCodesAreSecretReplaceableAndGuessingIsLimited(): void
    {
        $this->setUpCafe();
        $codes = $this->codes();
        $this->owner->json('PUT', '/api/v1/qr/settings?location_id=' . $this->o['location'], ['enabled' => true, 'only_when_open' => false]);
        $guest = $this->client('203.0.113.52');
        self::assertTrue($guest->json('GET', '/api/v1/guest/' . $codes['3'] . '/menu', [], false)['data']['available']);

        // Nieuwe code: de oude werkt niet meer. Tafel uitzetten: niet beschikbaar.
        $this->owner->json('POST', '/api/v1/qr/tables/' . $this->ids['t3'] . '/new-code');
        $guest->json('GET', '/api/v1/guest/' . $codes['3'] . '/menu', [], false);
        self::assertSame(404, $guest->status());
        $this->owner->json('PUT', '/api/v1/qr/tables/' . $this->ids['t2'], ['qr_enabled' => false]);
        self::assertFalse($guest->json('GET', '/api/v1/guest/' . $codes['2'] . '/menu', [], false)['data']['available']);
        $this->place($guest, $codes['2'], ['pils' => 1]);
        self::assertSame(409, $guest->status());
        self::assertCount(2, $this->codes(), 'Uitgeschakelde tafel: geen kaartje');

        // Raden: na 20 foute codes per IP-adres geblokkeerd (ook een geldige code).
        $attacker = $this->client('203.0.113.66');
        for ($i = 0; $i < 20; $i++) {
            $attacker->json('GET', '/api/v1/guest/T' . str_repeat('a', 21) . $i . '/menu', [], false);
        }
        $attacker->json('GET', '/api/v1/guest/' . $codes['1'] . '/menu', [], false);
        self::assertSame(429, $attacker->status());

        // Een andere vereniging kan de bestelling niet behandelen.
        $g = $this->place($guest, $codes['1'], ['pils' => 1]);
        self::assertSame(201, $guest->status(), $guest->last->content());
        $id = (int) $this->db->query('SELECT id FROM POS_guest_orders ORDER BY id DESC LIMIT 1')->fetchColumn();
        $mine = $this->owner;
        $this->setUpCafe('Café Ander', 'ander@example.test');
        $other = $this->device('192.0.2.151');
        $other->json('POST', "/api/v1/pos/guest-orders/$id/accept");
        self::assertSame(404, $other->status());
        $other->json('POST', "/api/v1/pos/guest-orders/$id/reject", ['reason' => 'nee']);
        self::assertSame(404, $other->status());
        self::assertSame([], $other->json('GET', '/api/v1/pos/guest-orders')['data']['orders']);
        $this->owner->json('GET', '/api/v1/qr?location_id=' . $mine->json('GET', '/api/v1/auth/me')['data']['locations'][0]['id']);
        self::assertSame(403, $this->owner->status(), 'Beheer van een andere vereniging');
    }

    public function testPaidModuleTrialSubscriptionAndInvoice(): void
    {
        $this->setUpCafe();
        $this->appConfig += [
            'invoicing.seller_name' => 'Omewiet', 'invoicing.seller_legal_form' => 'BV', 'invoicing.seller_address' => 'Kerkstraat 1',
            'invoicing.seller_postcode' => '9000', 'invoicing.seller_city' => 'Gent', 'invoicing.seller_company_number' => '0123.456.789', 'invoicing.seller_iban' => 'BE00 0000 0000 0000',
        ];
        // Een gewone (betalende) vereniging in de proef: module inbegrepen.
        $this->db->query("UPDATE POS_subscriptions SET complimentary = 0, module_qr_complimentary = 0, trial_ends_at = '2026-11-26 12:00:00'");
        $this->owner = $this->login('eigenaar@example.test');
        $codes = $this->codes();
        $v = $this->owner->json('GET', '/api/v1/billing')['data'];
        self::assertSame([true, false, true, 1000, 2000], [$v['modules']['qr']['active'], $v['modules']['qr']['subscribed'], $v['modules']['qr']['in_trial'], $v['modules']['qr']['price_cents'], $v['monthly_cents']]);
        $this->owner->json('PUT', '/api/v1/qr/settings?location_id=' . $this->o['location'], ['enabled' => true, 'only_when_open' => false]);
        self::assertSame(200, $this->owner->status());

        // Abonnement zonder module: na de proef is QR niet meer beschikbaar.
        $this->owner->json('POST', '/api/v1/billing/start');
        $this->mollie->pay($this->mollie->lastPaymentId());
        $this->owner->json('GET', '/api/v1/billing');
        $this->clock->advance(16 * 86400); // 27/11: proef voorbij, betaald tot 26/12
        $this->owner = $this->login('eigenaar@example.test');
        $guest = $this->client('203.0.113.53');
        $menu = $guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/menu', [], false)['data'];
        self::assertSame([false, []], [$menu['available'], $menu['products']]);
        $this->place($guest, $codes['1'], ['pils' => 1]);
        self::assertSame(409, $guest->status());

        // Module nemen: het Mollie-abonnement wordt € 30 vanaf de volgende betaling.
        $v = $this->owner->json('POST', '/api/v1/billing/modules/qr', ['on' => true])['data'];
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertSame([true, 3000], [$v['modules']['qr']['active'], $v['monthly_cents']]);
        $sub = array_values($this->mollie->subscriptions)[0];
        self::assertSame(['currency' => 'EUR', 'value' => '30.00'], $sub['amount']);
        self::assertTrue($guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/menu', [], false)['data']['available']);
        self::assertContains('billing.module_qr_on', $this->auditActions($this->o['org']));

        // Maandbetaling van € 30: factuur met twee regels.
        $rec = $this->mollie->recurring($sub['id']);
        $this->client('203.0.113.20')->json('POST', '/api/v1/webhooks/billing', ['id' => $rec], false);
        // Sprint 17: de onderdelen als echte factuurregels.
        $lines = $this->db->query('SELECT description, total_cents FROM POS_invoice_lines WHERE invoice_id = (SELECT MAX(id) FROM POS_invoices) ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
        self::assertStringStartsWith('Abonnement HorecaPOS, 1 maand', $lines[0][0]);
        self::assertStringStartsWith('Module QR-bestellen, 1 maand', $lines[1][0]);
        self::assertSame([2000, 1000], [(int) $lines[0][1], (int) $lines[1][1]]);

        // Opzeggen: tot het einde van de betaalde periode bruikbaar, daarna niet meer; € 20 vanaf de volgende betaling.
        $v = $this->owner->json('POST', '/api/v1/billing/modules/qr', ['on' => false])['data'];
        self::assertSame([true, false, 2000], [$v['modules']['qr']['active'], $v['modules']['qr']['subscribed'], $v['monthly_cents']]);
        self::assertSame(['currency' => 'EUR', 'value' => '20.00'], array_values($this->mollie->subscriptions)[0]['amount']);
        $this->clock->advance(70 * 86400);
        self::assertFalse($guest->json('GET', '/api/v1/guest/' . $codes['1'] . '/menu', [], false)['data']['available']);

        // Platformbeheer kan de module gratis geven; De Hoek (gratis) kan ze niet "nemen".
        $this->db->query('UPDATE POS_subscriptions SET module_qr_complimentary = 1');
        $this->owner = $this->login('eigenaar@example.test');
        $this->owner->json('POST', '/api/v1/billing/modules/qr', ['on' => true]);
        self::assertSame(409, $this->owner->status());
    }
}
