<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 13 (R1): functies aan/uit. Uit = verdwenen aan de kassa en geweigerd door de server;
 * de gegevens blijven en komen terug als de functie weer aan gaat.
 */
final class FeaturesTest extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;
    /** @var array<string, int> */
    private array $ids = [];

    private function setUpClub(): void
    {
        $this->o = $this->bootstrapOrganization('VC Functies');
        $this->owner = $this->login('eigenaar@example.test');
        $o = $this->owner;
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt']);
        $o->json('PUT', '/api/v1/club/settings?location_id=' . $this->o['location'], ['token_value_cents' => 100, 'member_prices_enabled' => true]);
        $cat = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        foreach ([['Pils', ['price_cents' => 200, 'token_count' => 2], []], ['Drankkaart 20', ['price_cents' => 2000], ['is_token_card' => true]],
            ['Lidgeld', ['price_cents' => 2500], ['is_membership' => true]]] as [$name, $v, $extra]) {
            $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'name' => $name, 'variants' => [$v]] + $extra);
        }
        foreach ($this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$this->o['org']])->fetchAll() as $r) {
            $this->ids[strtolower($r['name'])] = (int) $r['id'];
        }
        $this->ids['manager'] = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Mia', 'mia@example.test', '593712', true);
    }

    private function device(): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.84');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['manager'], 'pin' => '593712']);
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);

        return $d;
    }

    private function set(array $features): array
    {
        $r = $this->owner->json('PUT', '/api/v1/organization/features', $features)['data']['features'] ?? null;
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());

        return $r;
    }

    public function testNewOrganizationHasEverythingOnAndOnlyTheOwnerSwitches(): void
    {
        $this->setUpClub();
        self::assertSame(['tokens' => true, 'members' => true, 'member_prices' => true, 'events' => true, 'stock' => true],
            $this->owner->json('GET', '/api/v1/organization/features')['data']['features']);
        self::assertSame(true, $this->owner->json('GET', '/api/v1/auth/me')['data']['features']['members']);
        $mia = $this->login('mia@example.test', self::PASSWORD, '198.51.100.40');
        self::assertFalse($mia->json('GET', '/api/v1/organization/features')['data']['can_manage']);
        $mia->json('PUT', '/api/v1/organization/features', ['members' => false]);
        self::assertSame(403, $mia->status());
        $this->owner->json('PUT', '/api/v1/organization/features', ['members' => 'nee']);
        self::assertSame(422, $this->owner->status());
        self::assertSame(['tokens' => false, 'members' => false, 'member_prices' => true, 'events' => true, 'stock' => true], $this->set(['tokens' => false, 'members' => false]));
        self::assertContains('organization.features_changed', $this->auditActions($this->o['org']));
    }

    public function testTokensAndMembersOffDisappearFromTheTillAndAreRefused(): void
    {
        $this->setUpClub();
        $jan = $this->owner->json('POST', '/api/v1/members', ['first_name' => 'Jan', 'last_name' => 'Peeters', 'valid_until' => '2027-08-31'])['data']['member'];
        $this->set(['tokens' => false, 'members' => false]);
        $d = $this->device();
        $cat = $d->json('GET', '/api/v1/catalog')['data'];
        self::assertNull($cat['token_value_cents'], 'Geen vakjes');
        self::assertSame(['Pils'], array_column($cat['products'], 'name'), 'Geen drankkaart of lidgeld aan de kassa');
        self::assertFalse($cat['members']['enabled']);

        $o = $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 1]]])['data'];
        $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => [['order_line_id' => $o['sends'][0]['lines'][0]['id'], 'quantity' => 1]], 'payments' => [['method' => 'tokens', 'amount_cents' => 200]]]);
        self::assertSame(422, $d->status(), 'Drankkaart uit: betalen met vakjes geweigerd');
        $d->json('GET', '/api/v1/pos/members?q=jan');
        self::assertSame(409, $d->status());
        $d->json('POST', '/api/v1/pos/orders/' . $o['uuid'] . '/member', ['member_id' => $jan['id']]);
        self::assertSame(409, $d->status());
        $this->owner->json('GET', '/api/v1/members');
        self::assertSame(409, $this->owner->status());
        self::assertFalse($this->owner->json('GET', '/api/v1/members/settings')['data']['enabled'], 'Instellingen opvragen mag');

        // Weer aan: het lid is er nog.
        $this->set(['tokens' => true, 'members' => true]);
        self::assertSame(['Peeters'], array_column($this->owner->json('GET', '/api/v1/members')['data']['members'], 'last_name'));
        self::assertSame(100, $d->json('GET', '/api/v1/catalog')['data']['token_value_cents']);
    }

    public function testEventsAndStockOff(): void
    {
        $this->setUpClub();
        $q = '?location_id=' . $this->o['location'];
        $ev = $this->owner->json('POST', '/api/v1/events' . $q, ['name' => 'Fuif', 'starts_on' => '2026-11-11', 'ends_on' => '2026-11-11'])['data']['id'];
        $this->owner->json('PUT', "/api/v1/events/$ev/prices$q", ['prices' => [['variant_id' => $this->ids['pils'], 'price_cents' => 300]]]);
        $this->owner->json('POST', "/api/v1/events/$ev/activate$q", ['active' => true]);
        $d = $this->device();
        self::assertSame('Fuif', $d->json('GET', '/api/v1/catalog')['data']['event']['name']);

        $this->set(['events' => false, 'stock' => false]);
        self::assertNull($d->json('GET', '/api/v1/catalog')['data']['event'], 'Geen actief evenement meer');
        $o = $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 1]]])['data'];
        self::assertSame(200, $o['sends'][0]['lines'][0]['unit_price_cents'], 'Gewone prijs');
        $this->owner->json('GET', '/api/v1/events' . $q);
        self::assertSame(409, $this->owner->status());
        $this->owner->json('GET', '/api/v1/stock' . $q);
        self::assertSame(409, $this->owner->status());
        self::assertSame([], $d->json('GET', '/api/v1/pos/stock/low')['data']['low']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_stock_movements')->fetchColumn(), 'Geen voorraadbewegingen');

        $this->set(['events' => true]);
        self::assertSame('Fuif', $d->json('GET', '/api/v1/catalog')['data']['event']['name'], 'Weer aan: het evenement is terug');
    }
}
