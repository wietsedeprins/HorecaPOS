<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\TestClient;

final class CatalogApiTest extends ApiTestCase
{
    /** @return array{0: TestClient, 1: int} */
    private function pairedDevice(TestClient $admin, int $location, string $type = 'pos'): array
    {
        $created = $admin->json('POST', '/api/v1/devices', ['location_id' => $location, 'name' => 'Kassa', 'type' => $type])['data'];
        $device = $this->client('192.0.2.80');
        $device->json('POST', '/api/v1/device/pair', ['code' => $created['pairing_code']]);

        return [$device, $created['device_id']];
    }

    /** @return array{category: int, bar: int, kitchen: int} */
    private function basics(TestClient $owner, int $org): array
    {
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $category = $owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken', 'color' => '#1d4ed8'])['data']['id'];

        return ['category' => $category, 'bar' => (int) $areas['Bar'], 'kitchen' => (int) $areas['Keuken']];
    }

    /** @return array<string, mixed> */
    private function beer(int $category, int $area, array $overrides = []): array
    {
        return $overrides + [
            'category_id' => $category,
            'production_area_id' => $area,
            'name' => 'Pils',
            'tax_label_eat_in' => 'A',
            'tax_label_take_away' => 'A',
            'variants' => [['name' => '25 cl', 'price_cents' => 300, 'plu' => '101'], ['name' => '33 cl', 'price_cents' => 400]],
            'allergens' => [['allergen' => 'gluten', 'level' => 'contains']],
        ];
    }

    public function testNewOrganizationGetsDefaultAreasAndCatalogPermissions(): void
    {
        $o = $this->bootstrapOrganization();
        self::assertSame(['Bar', 'Keuken'], array_map('strval', $this->db->query('SELECT name FROM POS_production_areas WHERE organization_id = ? ORDER BY sort_order', [$o['org']])->fetchAll(\PDO::FETCH_COLUMN)));
        $perms = $this->login('eigenaar@example.test')->json('GET', '/api/v1/auth/me')['data']['locations'][0]['permissions'];
        self::assertContains('catalog.manage', $perms);
        self::assertContains('catalog.availability', $perms);
    }

    public function testCreateProductWithVariantsAndUpdateArchivesRemovedVariant(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $b = $this->basics($owner, $o['org']);
        $version = (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$o['org']])->fetchColumn();

        $id = $owner->json('POST', '/api/v1/catalog/products', $this->beer($b['category'], $b['bar']))['data']['id'];
        self::assertSame(201, $owner->status());
        self::assertGreaterThan($version, (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$o['org']])->fetchColumn());

        $admin = $owner->json('GET', '/api/v1/catalog/admin')['data'];
        $product = array_values(array_filter($admin['products'], static fn (array $p): bool => $p['id'] === $id))[0];
        self::assertSame([300, 400], array_column($product['variants'], 'price_cents'));
        self::assertSame([['allergen' => 'gluten', 'level' => 'contains']], $product['allergens']);
        [$small, $large] = $product['variants'];

        // Prijs wijzigen, grote variant weglaten, nieuwe variant toevoegen.
        $owner->json('PUT', "/api/v1/catalog/products/$id", $this->beer($b['category'], $b['bar'], ['variants' => [
            ['id' => $small['id'], 'name' => '25 cl', 'price_cents' => 320, 'plu' => '101'],
            ['name' => '50 cl', 'price_cents' => 600],
        ]]));
        self::assertSame(200, $owner->status());
        $statuses = $this->db->query('SELECT id, status FROM POS_product_variants WHERE product_id = ? ORDER BY id', [$id])->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame('archived', $statuses[$large['id']]);
        self::assertCount(3, $statuses);

        $change = $this->db->query("SELECT details FROM POS_audit_log WHERE action = 'catalog.price.changed'")->fetchColumn();
        self::assertSame(['variant_id' => $small['id'], 'old' => 300, 'new' => 320, 'old_take_away' => null, 'new_take_away' => null], json_decode((string) $change, true));
    }

    public function testValidation(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $b = $this->basics($owner, $o['org']);
        $cases = [
            'label E' => [['tax_label_eat_in' => 'E'], 'tax_label_eat_in'],
            'negatieve prijs' => [['variants' => [['price_cents' => -1]]], 'variants.0.price_cents'],
            'geen varianten' => [['variants' => []], 'variants'],
            'naamloze varianten' => [['variants' => [['price_cents' => 1], ['price_cents' => 2]]], 'variants.0.name'],
            'onbekend allergeen' => [['allergens' => [['allergen' => 'chocolade', 'level' => 'contains']]], 'allergens.0'],
            'foute kleur' => [['color' => 'rood'], 'color'],
            'onbekende categorie' => [['category_id' => 999999], 'category_id'],
        ];
        foreach ($cases as $label => [$overrides, $field]) {
            $body = $owner->json('POST', '/api/v1/catalog/products', $this->beer($b['category'], $b['bar'], $overrides));
            self::assertSame(422, $owner->status(), $label);
            self::assertArrayHasKey($field, $body['error']['fields'], $label);
        }
        $owner->json('POST', '/api/v1/catalog/products', $this->beer($b['category'], $b['bar']));
        $body = $owner->json('POST', '/api/v1/catalog/products', $this->beer($b['category'], $b['bar'], ['name' => 'Andere', 'variants' => [['price_cents' => 1, 'plu' => '101']]]));
        self::assertSame(422, $owner->status(), 'Dubbele PLU');
        self::assertArrayHasKey('variants.0.plu', $body['error']['fields']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_products')->fetchColumn());
    }

    public function testCategoryDepthIsLimitedToOneLevel(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $b = $this->basics($owner, $o['org']);
        $sub = $owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Bieren', 'parent_id' => $b['category']])['data']['id'];
        self::assertSame(201, $owner->status());
        $owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Trappisten', 'parent_id' => $sub]);
        self::assertSame(422, $owner->status());
        $owner->json('PUT', "/api/v1/catalog/categories/{$b['category']}", ['name' => 'Dranken', 'parent_id' => $b['category']]);
        self::assertSame(422, $owner->status(), 'Eigen hoofdcategorie');
    }

    public function testModifierGroupsWithAllergens(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $b = $this->basics($owner, $o['org']);
        $owner->json('POST', '/api/v1/catalog/modifier-groups', ['name' => 'Cuisson', 'min_select' => 2, 'max_select' => 1, 'modifiers' => [['name' => 'Saignant']]]);
        self::assertSame(422, $owner->status(), 'max < min');
        $owner->json('POST', '/api/v1/catalog/modifier-groups', ['name' => 'Cuisson', 'min_select' => 2, 'max_select' => 2, 'modifiers' => [['name' => 'Saignant']]]);
        self::assertSame(422, $owner->status(), 'Minder keuzes dan minimum');

        $group = $owner->json('POST', '/api/v1/catalog/modifier-groups', ['name' => 'Extra\'s', 'min_select' => 0, 'max_select' => 3, 'modifiers' => [
            ['name' => 'Extra kaas', 'price_delta_cents' => 150, 'allergens' => [['allergen' => 'milk', 'level' => 'contains']]],
            ['name' => 'Spek', 'price_delta_cents' => 200],
        ]])['data']['id'];
        self::assertSame(201, $owner->status());
        $owner->json('POST', '/api/v1/catalog/products', $this->beer($b['category'], $b['kitchen'], ['name' => 'Croque', 'tax_label_eat_in' => 'B', 'tax_label_take_away' => 'C', 'modifier_group_ids' => [$group]]));
        self::assertSame(201, $owner->status());
        $groups = $owner->json('GET', '/api/v1/catalog/admin')['data']['modifier_groups'];
        self::assertSame([['allergen' => 'milk', 'level' => 'contains']], $groups[0]['modifiers'][0]['allergens']);
    }

    public function testPermissions(): void
    {
        $o = $this->bootstrapOrganization();
        $this->createUser($o['org'], $o['location'], 'manager', 'Manager', 'manager@example.test', null, true);
        $manager = $this->login('manager@example.test');
        $b = $this->basics($manager, $o['org']);
        self::assertSame(201, $manager->status(), 'Manager beheert catalogus');

        // Eigen rol zonder catalogusrechten maar met back-office-toegang.
        $roleId = $this->login('eigenaar@example.test')->json('POST', '/api/v1/roles', ['code' => 'boekhouder', 'name' => 'Boekhouder', 'permissions' => ['backoffice.access', 'audit.view']])['data']['id'];
        $userId = $this->createUser($o['org'], $o['location'], 'waiter', 'Boekhouder', 'boek@example.test', null, true);
        $this->db->query('UPDATE POS_user_location_roles SET role_id = ? WHERE user_id = ?', [$roleId, $userId]);
        $accountant = $this->login('boek@example.test');
        $accountant->json('GET', '/api/v1/catalog/admin');
        self::assertSame(403, $accountant->status());
        $accountant->json('POST', '/api/v1/catalog/products', $this->beer($b['category'], $b['bar']));
        self::assertSame(403, $accountant->status());
        $accountant->json('POST', '/api/v1/catalog/import', ['csv' => "categorie;product;prijs;btw_ter_plaatse;btw_meenemen\nX;Y;1;A;A", 'dry_run' => false]);
        self::assertSame(403, $accountant->status());
    }

    public function testTenantIsolation(): void
    {
        $a = $this->bootstrapOrganization('Zaak A', 'a@example.test');
        $b = $this->bootstrapOrganization('Zaak B', 'b@example.test');
        $ownerA = $this->login('a@example.test');
        $ownerB = $this->login('b@example.test');
        $basicsB = $this->basics($ownerB, $b['org']);
        $productB = $ownerB->json('POST', '/api/v1/catalog/products', $this->beer($basicsB['category'], $basicsB['bar']))['data']['id'];
        $variantB = (int) $this->db->query('SELECT id FROM POS_product_variants WHERE product_id = ? LIMIT 1', [$productB])->fetchColumn();
        $basicsA = $this->basics($ownerA, $a['org']);

        self::assertSame([], $ownerA->json('GET', '/api/v1/catalog/admin')['data']['products']);
        $ownerA->json('PUT', "/api/v1/catalog/products/$productB", $this->beer($basicsA['category'], $basicsA['bar']));
        self::assertSame(404, $ownerA->status());
        $ownerA->json('POST', "/api/v1/catalog/products/$productB/archive");
        self::assertSame(404, $ownerA->status());
        $ownerA->json('POST', '/api/v1/catalog/products', $this->beer($basicsB['category'], $basicsA['bar']));
        self::assertSame(422, $ownerA->status(), 'Categorie van zaak B');
        $ownerA->json('POST', '/api/v1/catalog/products', $this->beer($basicsA['category'], $basicsB['bar']));
        self::assertSame(422, $ownerA->status(), 'Afdeling van zaak B');
        $ownerA->json('PUT', "/api/v1/catalog/variants/$variantB/locations/{$a['location']}", ['is_available' => false]);
        self::assertSame(404, $ownerA->status());
        $ownerA->json('PUT', "/api/v1/catalog/variants/$variantB/locations/{$b['location']}", ['is_available' => false]);
        self::assertSame(404, $ownerA->status());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_variant_location_settings')->fetchColumn());
    }

    public function testDeviceCatalogWithLocationPriceEtagAndArchive(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $b = $this->basics($owner, $o['org']);
        $id = $owner->json('POST', '/api/v1/catalog/products', $this->beer($b['category'], $b['bar']))['data']['id'];
        $variants = $this->db->query('SELECT id FROM POS_product_variants WHERE product_id = ? ORDER BY id', [$id])->fetchAll(\PDO::FETCH_COLUMN);
        [$device] = $this->pairedDevice($owner, $o['location']);

        $catalog = $device->json('GET', '/api/v1/catalog');
        self::assertSame(200, $device->status());
        $etag = (string) $device->last->header('ETag');
        self::assertSame(['A' => 2100, 'B' => 1200, 'C' => 600, 'D' => 0], $catalog['data']['tax_rates']);
        self::assertSame('Pils', $catalog['data']['products'][0]['name']);
        self::assertSame([300, 400], array_column($catalog['data']['products'][0]['variants'], 'price_cents'));

        // Niets veranderd: 304 zonder inhoud.
        $device->json('GET', '/api/v1/catalog', [], true);
        $request = new \App\Core\Http\Request('GET', '/api/v1/catalog', [], [], ['If-None-Match' => $etag], $device->cookies, ['REMOTE_ADDR' => $device->ip]);
        $response = $this->app($device->session)->handle($request);
        self::assertSame(304, $response->status());
        self::assertSame('', $response->content());

        // Afwijkende prijs voor deze vestiging + uitverkocht: nieuwe ETag en nieuwe waarden.
        $owner->json('PUT', "/api/v1/catalog/variants/{$variants[0]}/locations/{$o['location']}", ['price_cents' => 350, 'is_available' => false]);
        self::assertSame(200, $owner->status());
        $catalog = $device->json('GET', '/api/v1/catalog');
        self::assertNotSame($etag, $device->last->header('ETag'));
        $variant = $catalog['data']['products'][0]['variants'][0];
        self::assertSame(350, $variant['price_cents']);
        self::assertSame(350, $variant['take_away_price_cents']);
        self::assertFalse($variant['is_available']);

        // Gearchiveerd product verdwijnt van de kassa.
        $owner->json('POST', "/api/v1/catalog/products/$id/archive");
        self::assertSame([], $device->json('GET', '/api/v1/catalog')['data']['products']);
        $owner->json('POST', "/api/v1/catalog/products/$id/restore");
        self::assertCount(1, $device->json('GET', '/api/v1/catalog')['data']['products']);
    }

    public function testTaxRateFollowsTheBelgianDate(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        [$device] = $this->pairedDevice($owner, $o['location']);
        // Fictieve tariefwijziging (alleen in de testdatabase).
        $this->db->query("UPDATE POS_tax_rates SET valid_until = '2027-01-01' WHERE label = 'B'");
        $this->db->query("INSERT INTO POS_tax_rates (country_code, label, rate_basis_points, valid_from, description) VALUES ('BE', 'B', 1000, '2027-01-01', 'Test')");
        try {
            $this->clock = new \App\Core\Clock\FixedClock('2026-12-31 22:30:00'); // 23:30 in Brussel: nog 2026
            self::assertSame(1200, $device->json('GET', '/api/v1/catalog')['data']['tax_rates']['B']);
            $this->clock = new \App\Core\Clock\FixedClock('2026-12-31 23:30:00'); // 00:30 in Brussel: al 2027
            self::assertSame(1000, $device->json('GET', '/api/v1/catalog')['data']['tax_rates']['B']);
        } finally {
            $this->db->query("DELETE FROM POS_tax_rates WHERE description = 'Test'");
            $this->db->query("UPDATE POS_tax_rates SET valid_until = NULL WHERE label = 'B'");
        }
    }

    public function testAvailabilityFromDeviceRequiresStaffWithPermission(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $b = $this->basics($owner, $o['org']);
        $id = $owner->json('POST', '/api/v1/catalog/products', $this->beer($b['category'], $b['bar']))['data']['id'];
        $variant = (int) $this->db->query('SELECT id FROM POS_product_variants WHERE product_id = ? ORDER BY id LIMIT 1', [$id])->fetchColumn();
        $waiter = $this->createUser($o['org'], $o['location'], 'waiter', 'Kelner', null, '4826');
        $barman = $this->createUser($o['org'], $o['location'], 'bar', 'Barman', null, '593712');
        [$device] = $this->pairedDevice($owner, $o['location']);

        $device->json('POST', "/api/v1/device/catalog/variants/$variant/availability", ['is_available' => false]);
        self::assertSame(401, $device->status(), 'Niemand aangemeld');

        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => '4826']);
        $device->json('POST', "/api/v1/device/catalog/variants/$variant/availability", ['is_available' => false]);
        self::assertSame(403, $device->status(), 'Bediening mag dit niet');

        $device->json('POST', '/api/v1/device/staff/lock');
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $barman, 'pin' => '593712']);
        $device->json('POST', "/api/v1/device/catalog/variants/$variant/availability", ['is_available' => false]);
        self::assertSame(200, $device->status());
        self::assertFalse($device->json('GET', '/api/v1/catalog')['data']['products'][0]['variants'][0]['is_available']);

        $row = $this->db->query("SELECT actor_user_id, actor_device_id FROM POS_audit_log WHERE action = 'catalog.availability.changed'")->fetch();
        self::assertSame($barman, (int) $row['actor_user_id']);
        self::assertNotNull($row['actor_device_id']);
    }

    public function testCsvImportDryRunErrorsAndSuccess(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $bad = "\xEF\xBB\xBFCategorie;Product;Variant;Prijs;Prijs meenemen;BTW ter plaatse;BTW meenemen;Afdeling;PLU\n"
            . "Dranken;Cola;;2,80;;A;C;Bar;201\n"
            . "Dranken;Pils;25 cl;3,00;;A;A;Bar;202\n"
            . "Dranken;Pils;33 cl;drie;;A;A;Bar;\n"
            . "Eten;Croque;;8,50;;B;X;Keuken;201\n";
        $result = $owner->json('POST', '/api/v1/catalog/import', ['csv' => $bad, 'dry_run' => false])['data'];
        self::assertFalse($result['valid']);
        self::assertFalse($result['imported']);
        self::assertSame([4, 5], array_column($result['errors'], 'line'));
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_products')->fetchColumn(), 'Alles of niets');

        $good = "categorie,product,variant,prijs,prijs_meenemen,btw_ter_plaatse,btw_meenemen,afdeling,plu\n"
            . "Dranken,Cola,,\"2,80\",,A,C,Bar,201\n"
            . "Dranken,Pils,25 cl,3.00,,A,A,Bar,202\n"
            . "Dranken,Pils,33 cl,4,,A,A,Bar,\n"
            . "Eten,Croque monsieur,,\"8,50\",\"8,00\",B,C,Keuken,\n"
            . "Desserts,Dame blanche,,7.5,,B,C,Patisserie,\n";
        $dry = $owner->json('POST', '/api/v1/catalog/import', ['csv' => $good, 'dry_run' => true])['data'];
        self::assertTrue($dry['valid']);
        self::assertSame(['products' => 4, 'variants' => 5, 'new_categories' => 3, 'new_areas' => 1], $dry['summary']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_products')->fetchColumn(), 'Proefrun schrijft niets');

        $done = $owner->json('POST', '/api/v1/catalog/import', ['csv' => $good, 'dry_run' => false])['data'];
        self::assertTrue($done['imported']);
        $rows = $this->db->query('SELECT p.name, v.name AS variant, v.price_cents, v.take_away_price_cents FROM POS_products p JOIN POS_product_variants v ON v.product_id = p.id ORDER BY p.id, v.id')->fetchAll();
        self::assertSame([
            ['name' => 'Cola', 'variant' => null, 'price_cents' => 280, 'take_away_price_cents' => null],
            ['name' => 'Pils', 'variant' => '25 cl', 'price_cents' => 300, 'take_away_price_cents' => null],
            ['name' => 'Pils', 'variant' => '33 cl', 'price_cents' => 400, 'take_away_price_cents' => null],
            ['name' => 'Croque monsieur', 'variant' => null, 'price_cents' => 850, 'take_away_price_cents' => 800],
            ['name' => 'Dame blanche', 'variant' => null, 'price_cents' => 750, 'take_away_price_cents' => null],
        ], $rows);
        self::assertContains('catalog.imported', $this->auditActions($o['org']));

        $again = $owner->json('POST', '/api/v1/catalog/import', ['csv' => $good, 'dry_run' => true])['data'];
        self::assertFalse($again['valid'], 'Opnieuw importeren: producten bestaan al / PLU in gebruik');
    }
}
