<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 13 (R2/R3): verwijderen. Zonder historiek echt wissen; met historiek verbergen (terug te
 * halen), zodat tickets, rapporten en de audit-log blijven kloppen.
 */
final class RemoveTest extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    private function setUpOrg(): void
    {
        $this->o = $this->bootstrapOrganization('VC Opruimen');
        $this->owner = $this->login('eigenaar@example.test');
    }

    private function names(string $path, string $key, string $field = 'display_name'): array
    {
        return array_column($this->owner->json('GET', $path)['data'][$key], $field);
    }

    public function testStaffWithoutHistoryIsDeletedWithHistoryHidden(): void
    {
        $this->setUpOrg();
        $nieuw = $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Vergissing', null, '1357');
        $tom = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Tom', 'tom@example.test', '2468', true);
        $this->login('tom@example.test', self::PASSWORD, '198.51.100.50'); // Tom meldde zich al aan → historiek

        self::assertSame('deleted', $this->owner->json('POST', "/api/v1/users/$nieuw/delete")['data']['result']);
        self::assertFalse($this->db->query('SELECT 1 FROM POS_users WHERE id = ?', [$nieuw])->fetchColumn(), 'Echt gewist');

        self::assertSame('archived', $this->owner->json('POST', "/api/v1/users/$tom/delete")['data']['result']);
        self::assertSame(['disabled', true], [(string) $this->db->query('SELECT status FROM POS_users WHERE id = ?', [$tom])->fetchColumn(),
            $this->db->query('SELECT archived_at FROM POS_users WHERE id = ?', [$tom])->fetchColumn() !== null]);
        self::assertNotContains('Tom', $this->names('/api/v1/users', 'users'));
        self::assertContains('Tom', $this->names('/api/v1/users?archived=1', 'users'), 'Toon verwijderd');
        $listed = array_column($this->owner->json('GET', '/api/v1/users?archived=1')['data']['users'], 'archived_at', 'display_name');
        self::assertNotNull($listed['Tom'], 'Het scherm herkent verborgen personeel aan archived_at (knop Terughalen)');
        $l = $this->client('198.51.100.51');
        $l->json('POST', '/api/v1/auth/login', ['email' => 'tom@example.test', 'password' => self::PASSWORD]);
        self::assertSame(401, $l->status(), 'Kan zich niet meer aanmelden');

        $this->owner->json('POST', "/api/v1/users/$tom/restore");
        self::assertContains('Tom', $this->names('/api/v1/users', 'users'), 'Terug in de lijst (nog uitgeschakeld)');
        // Jezelf of de laatste eigenaar verwijderen: geweigerd.
        $this->owner->json('POST', '/api/v1/users/' . $this->o['owner'] . '/delete');
        self::assertSame(409, $this->owner->status());
        self::assertContains('user.deleted', $this->auditActions($this->o['org']));
        self::assertContains('user.archived', $this->auditActions($this->o['org']));
    }

    public function testDevicesNeverPairedAreDeletedOthersRevokedAndHidden(): void
    {
        $this->setUpOrg();
        $pending = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Nooit gekoppeld', 'type' => 'tablet'])['data'];
        $used = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data'];
        $tablet = $this->client('192.0.2.90');
        $tablet->json('POST', '/api/v1/device/pair', ['code' => $used['pairing_code']]);

        self::assertSame('deleted', $this->owner->json('POST', '/api/v1/devices/' . $pending['device_id'] . '/delete')['data']['result']);
        self::assertSame('archived', $this->owner->json('POST', '/api/v1/devices/' . $used['device_id'] . '/delete')['data']['result']);
        self::assertSame('revoked', $this->db->query('SELECT status FROM POS_devices WHERE id = ?', [$used['device_id']])->fetchColumn(), 'Ingetrokken');
        self::assertSame([], $this->names('/api/v1/devices', 'devices', 'name'));
        self::assertSame(['Toog'], $this->names('/api/v1/devices?archived=1', 'devices', 'name'));
        self::assertNotNull($this->owner->json('GET', '/api/v1/devices?archived=1')['data']['devices'][0]['archived_at']);
        $tablet->json('GET', '/api/v1/device');
        self::assertSame(401, $tablet->status(), 'Het toestel werkt niet meer');
        $this->owner->json('POST', '/api/v1/devices/' . $used['device_id'] . '/restore');
        self::assertSame(['Toog'], $this->names('/api/v1/devices', 'devices', 'name'));
    }

    public function testCatalogItemsDeletedWhenUnusedHiddenWhenUsed(): void
    {
        $this->setUpOrg();
        $o = $this->owner;
        $bar = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Bar'", [$this->o['org']])->fetchColumn();
        $cat = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $leeg = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Leeg'])['data']['id'];
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $bar, 'name' => 'Pils', 'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 200]]]);
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'name' => 'Typfout', 'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 100]]]);
        $grp = $o->json('POST', '/api/v1/catalog/modifier-groups', ['name' => 'Extra', 'min_select' => 0, 'max_select' => 1, 'modifiers' => [['name' => 'Citroen']]])['data']['id'];
        $ids = $this->db->query('SELECT p.name, p.id, v.id AS v FROM POS_products p JOIN POS_product_variants v ON v.product_id = p.id WHERE p.organization_id = ?', [$this->o['org']])->fetchAll(\PDO::FETCH_UNIQUE);

        // Pils werd besteld (historiek).
        $staff = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Mia', null, '593712');
        $code = $o->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.91');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $staff, 'pin' => '593712']);
        $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [['variant_id' => (int) $ids['Pils']['v'], 'quantity' => 1]]]);
        self::assertSame(201, $d->status(), $d->last->content());

        $del = fn (string $kind, int $id): string => $o->json('POST', "/api/v1/catalog/$kind/$id/delete")['data']['result'];
        self::assertSame('deleted', $del('products', (int) $ids['Typfout']['id']));
        self::assertSame('archived', $del('products', (int) $ids['Pils']['id']), 'Besteld: verbergen');
        self::assertSame('deleted', $del('categories', $leeg));
        self::assertSame('archived', $del('categories', $cat), 'Bevat nog (verborgen) producten');
        self::assertSame('deleted', $del('modifier-groups', $grp));
        self::assertSame('archived', $del('areas', $bar), 'Er gingen al bestellingen naar de bar');

        $admin = $o->json('GET', '/api/v1/catalog/admin')['data'];
        self::assertSame(['Pils'], array_column($admin['products'], 'name'));
        self::assertNotNull(array_column($admin['categories'], 'archived_at', 'name')['Dranken']);
        self::assertSame([], $d->json('GET', '/api/v1/catalog')['data']['products'], 'Niets meer aan de kassa');
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines')->fetchColumn(), 'De bestelling blijft');

        $o->json('POST', "/api/v1/catalog/categories/$cat/restore");
        $o->json('POST', '/api/v1/catalog/products/' . $ids['Pils']['id'] . '/restore');
        $o->json('POST', "/api/v1/catalog/areas/$bar/restore");
        self::assertSame(['Pils'], array_column($d->json('GET', '/api/v1/catalog')['data']['products'], 'name'), 'Teruggezet');
    }
}
