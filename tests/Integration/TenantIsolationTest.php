<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Router;
use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 10 (N9): isolatie tussen organisaties over ALLE routes. Organisatie B (eigenaar in
 * Beheer én een toestel aan de kassa) roept elke route aan met de id's, uuid's en vestiging van
 * organisatie A. Verwacht:
 *  - geen enkel antwoord bevat gegevens van A (alle namen van A bevatten "Alfa");
 *  - een GET met een id van A geeft nooit 2xx;
 *  - geen enkele rij van A is gewijzigd (vingerafdruk van alle tabellen met organization_id).
 * Een nieuwe route wordt automatisch meegetest.
 */
final class TenantIsolationTest extends ApiTestCase
{
    /** Routes die niet bij een organisatie horen (eigen beveiliging, elders getest) of de sessie beëindigen. */
    private const SKIP = ['#^/api/v1/platform/#', '#^/api/v1/webhooks/#', '#logout#', '#^/api/v1/setup#', '#^/api/v1/signup#', '#^/api/v1/auth/password/#',
        // Sprint 14: gast via QR-code (geen sessie; de geheime code bepaalt de tafel, zie QrOrderingTest).
        '#^/api/v1/guest/#',
        // Sprint 16: de printer zelf (geheime sleutel, zie DirectPrintTest) en het publieke aanvraagformulier (HardwareTest).
        '#^/api/v1/print/sdp/#', '#^/api/v1/hardware/(catalog|requests)$#'];

    /** Padsegment vóór een parameter → tabel waaruit het id van A komt. */
    private const ID_TABLES = [
        'roles' => 'POS_roles', 'users' => 'POS_users', 'devices' => 'POS_devices', 'categories' => 'POS_categories',
        'products' => 'POS_products', 'modifier-groups' => 'POS_modifier_groups', 'variants' => 'POS_product_variants',
        'locations' => 'POS_locations', 'lines' => 'POS_order_lines', 'sends' => 'POS_order_sends', 'tickets' => 'POS_tickets',
        'z' => 'POS_z_reports', 'jobs' => 'POS_print_jobs', 'printers' => 'POS_printers', 'terminals' => 'POS_payment_terminals',
        'terminal-payments' => 'POS_terminal_payments', 'cash-categories' => 'POS_cash_categories', 'events' => 'POS_events',
        'costs' => 'POS_event_costs', 'tables' => 'POS_tables', 'catalog/areas' => 'POS_production_areas', 'floor/areas' => 'POS_floor_areas',
        'orders' => 'POS_orders', 'invoices' => 'POS_invoices', 'members' => 'POS_members',
        'guest-orders' => 'POS_guest_orders', 'points' => 'POS_qr_points', 'kiosk/img' => 'POS_products',
        'hardware/orders' => 'POS_hw_orders', 'hardware/rentals' => 'POS_hw_rentals',
        'organization/locations' => 'POS_locations', 'offline-issues' => 'POS_offline_issues', 'suppliers' => 'POS_suppliers',
        'menus' => 'POS_menus',
    ];

    /** @var array<string, int|string> */
    private array $a = [];
    /** @var list<string> tabellen zonder rij van A (die routes krijgen een onbestaand id) */
    private array $missing = [];

    private function setUpAlfa(): void
    {
        // Facturen aan (Sprint 11), zodat A een factuur heeft.
        $this->appConfig = ['invoicing.seller_name' => 'Omewiet', 'invoicing.seller_address' => 'Kerkstraat 1', 'invoicing.seller_city' => 'Gent', 'invoicing.seller_company_number' => '0123456789'];
        $o = $this->bootstrapOrganization('VC Alfa', 'alfa@example.test');
        $owner = $this->login('alfa@example.test', self::PASSWORD, '198.51.100.41');
        $org = $o['org'];
        $bar = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Bar'", [$org])->fetchColumn();
        $cat = $owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken Alfa'])['data']['id'];
        $owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $bar, 'name' => 'Pils Alfa',
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 200]]]);
        $owner->json('POST', '/api/v1/catalog/modifier-groups', ['name' => 'Extra Alfa', 'min_select' => 0, 'max_select' => 1, 'modifiers' => [['name' => 'Citroen Alfa']]]);
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$o['location']])->fetchColumn();
        $owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 2]);
        $q = '?location_id=' . $o['location'];
        $event = $owner->json('POST', '/api/v1/events' . $q, ['name' => 'Fuif Alfa', 'starts_on' => '2026-11-11', 'ends_on' => '2026-11-12'])['data']['id'];
        $owner->json('POST', "/api/v1/events/$event/costs$q", ['amount_cents' => 4000, 'description' => 'Traiteur Alfa']);
        $owner->json('POST', '/api/v1/club/cash-categories' . $q, ['name' => 'Sponsoring Alfa', 'direction' => 'in']);
        $staff = $this->createUser($org, $o['location'], 'manager', 'Kassa Alfa', null, '593712');
        $owner->json('POST', '/api/v1/members', ['first_name' => 'Jan', 'last_name' => 'Alfaman', 'email' => 'jan@alfa.example', 'valid_until' => '2027-08-31']);
        self::assertSame(201, $owner->status(), $owner->last->content());
        $code = $owner->json('POST', '/api/v1/devices', ['location_id' => $o['location'], 'name' => 'Toog Alfa', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('198.51.100.42');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $staff, 'pin' => '593712']);
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $variant = (int) $this->db->query('SELECT id FROM POS_product_variants WHERE organization_id = ?', [$org])->fetchColumn();
        $table = (int) $this->db->query('SELECT id FROM POS_tables WHERE organization_id = ?', [$org])->fetchColumn();
        $orderUuid = Uuid::v7();
        $order = $d->json('POST', "/api/v1/pos/orders/$orderUuid/sends", ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $table],
            'lines' => [['variant_id' => $variant, 'quantity' => 3]]])['data'];
        $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => [['order_line_id' => $order['sends'][0]['lines'][0]['id'], 'quantity' => 3]],
            'payments' => [['method' => 'cash', 'tendered_cents' => 600]]]);
        self::assertSame(201, $d->status(), $d->last->content());
        $expected = $d->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'];
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => $expected, 'counts' => []]);
        $d->json('POST', '/api/v1/pos/reports/z');
        self::assertSame(201, $d->status(), $d->last->content());
        // Een tweede, open bestelling (tafel 2) voor de routes op een lopende bestelling.
        $open = Uuid::v7();
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $d->json('POST', "/api/v1/pos/orders/$open/sends", ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [['variant_id' => $variant, 'quantity' => 1]]]);
        self::assertSame(201, $d->status(), $d->last->content());

        $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Billing\InvoiceService::class)->forPayment($org, 'tr_alfa1234', 2000, null, null);
        // Sprint 15: een QR-punt van Alfa.
        $owner->json('POST', '/api/v1/qr/points?location_id=' . $o['location'], ['name' => 'Feesttent Alfa']);
        // Sprint 14: een wachtende QR-bestelling van Alfa.
        $this->db->query("INSERT INTO POS_guest_orders (public_id, organization_id, location_id, table_id, status, total_cents, created_at) VALUES ('alfaalfaalfaalfaalfaal', ?, ?, ?, 'pending', 200, '2026-11-11 11:59:00')", [$org, $o['location'], $table]);
        // Sprint 16: een betaalde hardwarebestelling en een betaalde huur van Alfa.
        $this->db->query("INSERT INTO POS_hw_orders (organization_id, status, delivery, total_cents, created_at) VALUES (?, 'paid', 'pickup', 1000, '2026-11-11 11:00:00')", [$org]);
        $this->db->query("INSERT INTO POS_hw_bundles (kind, name, price_cents) VALUES ('rental', 'Koffer', 1000)");
        $this->db->query("INSERT INTO POS_hw_rentals (organization_id, bundle_id, starts_on, ends_on, status, delivery, price_cents, deposit_cents, created_at)
            VALUES (?, LAST_INSERT_ID(), '2026-11-26', '2026-11-30', 'paid', 'pickup', 1000, 0, '2026-11-11 11:00:00')", [$org]);
        // Sprint 21A: een open offline-melding van Alfa (Nagekeken zetten mag B niet).
        $this->db->query("INSERT INTO POS_offline_issues (organization_id, location_id, op_uuid, op_type, status, flags, occurred_at, created_at)
            VALUES (?, ?, ?, 'pay', 'flagged', 'late', '2026-11-11 11:00:00', '2026-11-11 11:00:00')", [$org, $o['location'], Uuid::toBinary(Uuid::v7())]);
        // Sprint 23: een leverancier van Alfa (B mag hem niet wijzigen).
        $this->db->query("INSERT INTO POS_suppliers (organization_id, name, created_at) VALUES (?, 'Drankenhandel Alfa', '2026-11-11 11:00:00')", [$org]);
        // Sprint 26: een menu van Alfa (B mag het niet lezen, wijzigen of verwijderen), met vertaling en suggestie.
        $cat = (int) $this->db->query('SELECT MAX(id) FROM POS_categories WHERE organization_id = ?', [$org])->fetchColumn();
        $this->db->query("INSERT INTO POS_menus (organization_id, category_id, name, price_cents) VALUES (?, ?, 'Menu Alfa', 1000)", [$org, $cat]);
        $menuId = (int) $this->db->pdo()->lastInsertId();
        $this->db->query("INSERT INTO POS_menu_slots (organization_id, menu_id, name, position) VALUES (?, ?, 'Hoofd', 0)", [$org, $menuId]);
        $this->db->query('INSERT INTO POS_menu_slot_options (organization_id, slot_id, variant_id) VALUES (?, LAST_INSERT_ID(), ?)', [$org, $variant]);
        $this->db->query("INSERT INTO POS_translations (organization_id, entity, entity_id, field, language, text) VALUES (?, 'menu', ?, 'name', 'fr', 'Menu Alpha')", [$org, $menuId]);
        $this->a = ['org' => $org, 'location' => $o['location'], 'uuid' => $open, 'variant' => $variant, 'table' => $table];
        foreach (array_unique(self::ID_TABLES) as $t) {
            $id = $this->db->query("SELECT MAX(id) FROM $t WHERE organization_id = ?", [$org])->fetchColumn();
            if ($id === null || $id === false) {
                $this->missing[] = $t;
            }
            $this->a[$t] = $id === null || $id === false ? 999999 : (int) $id;
        }
        $tp = $this->db->query('SELECT uuid FROM POS_terminal_payments WHERE organization_id = ? LIMIT 1', [$org])->fetchColumn();
        $this->a['tp_uuid'] = is_string($tp) ? Uuid::toString($tp) : Uuid::v7();
    }

    /** Vingerafdruk van alle rijen van A: aantal en checksum per tabel. @return array<string, string> */
    private function fingerprint(int $org): array
    {
        $out = [];
        $tables = $this->db->query("SELECT table_name, GROUP_CONCAT(column_name ORDER BY ordinal_position) FROM information_schema.columns
            WHERE table_schema = DATABASE() AND table_name IN (SELECT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'organization_id')
            GROUP BY table_name")->fetchAll(\PDO::FETCH_KEY_PAIR);
        foreach ($tables as $t => $cols) {
            $list = implode(',', array_map(static fn (string $c): string => "COALESCE(HEX(`$c`), '∅')", explode(',', (string) $cols)));
            $r = $this->db->query("SELECT COUNT(*), COALESCE(BIT_XOR(CRC32(CONCAT_WS('|', $list))), 0) FROM `$t` WHERE organization_id = ?", [$org])->fetch(\PDO::FETCH_NUM);
            $out[$t] = $r[0] . ':' . $r[1];
        }
        ksort($out);

        return $out;
    }

    private function fill(string $path): string
    {
        $path = (string) preg_replace('#\{kind:[^}]+\}#', 'products', $path); // Sprint 13: /catalog/{kind}/{id}/delete
        return (string) preg_replace_callback('#\{(\w+)(?::[^}]+)?\}#', function (array $m) use ($path): string {
            $name = $m[1];
            if ($name === 'action') {
                return 'reopen'; // Sprint 17: /organization/locations/{id}/{action}
            }
            if ($name === 'kind') {
                return 'sales';
            }
            if ($name === 'uuid') {
                return str_contains($path, 'terminal-payments') ? (string) $this->a['tp_uuid'] : (string) $this->a['uuid'];
            }
            if ($name === 'locationId') {
                return (string) $this->a['location'];
            }
            if ($name === 'variantId') {
                return (string) $this->a['POS_product_variants'];
            }
            if ($name === 'costId') {
                return (string) $this->a['POS_event_costs'];
            }
            // {id}: het segment ervoor bepaalt de tabel (catalog/areas vs floor/areas).
            $before = substr($path, 0, (int) strpos($path, $m[0]));
            $segments = array_values(array_filter(explode('/', $before)));
            $two = implode('/', array_slice($segments, -2));
            $one = (string) end($segments);
            $table = self::ID_TABLES[$two] ?? self::ID_TABLES[$one] ?? null;
            self::assertNotNull($table, "Geen tabel gekend voor {$m[0]} in $path: voeg ze toe aan ID_TABLES");

            return (string) $this->a[$table];
        }, $path);
    }

    public function testOrganizationBCannotReadOrChangeAnythingOfOrganizationA(): void
    {
        $this->setUpAlfa();
        self::assertSame(['POS_print_jobs', 'POS_printers', 'POS_payment_terminals', 'POS_terminal_payments'], $this->missing,
            'Voor deze tabellen maakt de test (nog) geen rij aan; hun routes krijgen een onbestaand id');
        $before = $this->fingerprint((int) $this->a['org']);

        $b = $this->bootstrapOrganization('VC Beta', 'beta@example.test');
        $staff = $this->createUser($b['org'], $b['location'], 'manager', 'Kassa Beta', null, '1357');
        $owner = $this->login('beta@example.test', self::PASSWORD, '198.51.100.43');
        $code = $owner->json('POST', '/api/v1/devices', ['location_id' => $b['location'], 'name' => 'Toog Beta', 'type' => 'tablet'])['data']['pairing_code'];
        $device = $this->client('198.51.100.44');
        $device->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $staffLogin = static function (TestClient $d) use ($staff): void {
            $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $staff, 'pin' => '1357']);
        };
        $staffLogin($device);

        $body = [
            'location_id' => $this->a['location'], 'id' => $this->a['POS_products'], 'product_id' => $this->a['POS_products'],
            'variant_id' => $this->a['variant'], 'category_id' => $this->a['POS_categories'], 'production_area_id' => $this->a['POS_production_areas'],
            'table_id' => $this->a['table'], 'floor_area_id' => $this->a['POS_floor_areas'], 'user_id' => $this->a['POS_users'], 'role_id' => $this->a['POS_roles'],
            'event_id' => $this->a['POS_events'], 'device_id' => $this->a['POS_devices'], 'member' => true, 'name' => 'Beta poging', 'quantity' => 1,
            'order' => ['order_type' => 'table', 'table_id' => $this->a['table']], 'batch_uuid' => Uuid::v7(), 'ticket_uuid' => Uuid::v7(),
            'lines' => [['variant_id' => $this->a['variant'], 'quantity' => 1, 'order_line_id' => $this->a['POS_order_lines']]],
            'payments' => [['method' => 'cash', 'tendered_cents' => 1000]], 'target_order_uuid' => $this->a['uuid'], 'reason' => 'test isolatie',
        ];

        $router = new Router();
        foreach (require dirname(__DIR__, 2) . '/config/modules.php' as $module) {
            $file = dirname(__DIR__, 2) . "/app/Modules/$module/routes.php";
            if (is_file($file)) {
                (require $file)($router);
            }
        }
        $tested = 0;
        $withId = 0;
        foreach ($router->routes() as $route) {
            if (!str_starts_with($route->path, '/api/') || array_filter(self::SKIP, static fn (string $re): bool => preg_match($re, $route->path) === 1) !== []) {
                continue;
            }
            $method = $route->methods[0];
            $hasParam = str_contains($route->path, '{');
            $path = $this->fill($route->path);
            $path .= (str_contains($path, '?') ? '&' : '?') . 'location_id=' . $this->a['location'];
            $isDevice = preg_match('#^/api/v1/(pos|device|kds|print/bridge)(/|$)|^/api/v1/catalog$#', $route->path) === 1;
            foreach ($isDevice ? [$device] : [$owner] as $client) {
                $response = $client->json($method, $path, $method === 'GET' ? [] : $body);
                if ($client->status() === 401 && $client === $owner) { // bv. herauthenticatie: opnieuw aanmelden en nog eens
                    $owner = $this->login('beta@example.test', self::PASSWORD, '198.51.100.43');
                    $client = $owner;
                    $client->json($method, $path, $method === 'GET' ? [] : $body);
                } elseif ($client->status() === 401) {
                    $staffLogin($device);
                    $client->json($method, $path, $method === 'GET' ? [] : $body);
                }
                $content = $client->last->content();
                self::assertStringNotContainsString('Alfa', $content, "$method {$route->path} lekt gegevens van A");
                if ($hasParam && $method === 'GET') {
                    self::assertGreaterThanOrEqual(400, $client->status(), "GET {$route->path} met een id van A gaf {$client->status()}");
                    $withId++;
                }
                $tested++;
                unset($response);
            }
        }
        self::assertGreaterThan(150, $tested, 'Alle routes overlopen');
        self::assertGreaterThan(10, $withId);
        self::assertSame($before, $this->fingerprint((int) $this->a['org']), 'Geen enkele rij van A gewijzigd');
    }
}
