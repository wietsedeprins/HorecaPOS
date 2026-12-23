<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Migrator;
use App\Core\Database\SqlSplitter;

/**
 * Bootst de productie-update na: database op Sprint 1 met een bestaande zaak (rollen zonder
 * catalogusrechten, plus een eigen rol), daarna het phpMyAdmin-script met alleen de nieuwe migraties.
 */
final class UpgradePathTest extends DatabaseTestCase
{
    private const LAST_SPRINT_1 = '2026_11_11_000006_create_auth_throttle';
    private const LAST_SPRINT_2 = '2026_11_21_000006_add_catalog_version_and_permissions';
    private const LAST_SPRINT_3 = '2026_11_21_000010_add_order_permissions';
    private const LAST_SPRINT_4 = '2026_11_21_000015_add_order_merge';
    private const LAST_SPRINT_5 = '2026_11_22_000001_create_printing';
    private const LAST_SPRINT_7 = '2026_11_23_000001_create_terminal_payments';
    private const LAST_SPRINT_8 = '2026_11_23_000002_create_stock';
    private const LAST_LIVE = '2026_11_23_000003_add_vat_regime';
    private const LAST_SPRINT_9 = '2026_11_23_000004_create_club_features';
    private const LAST_SPRINT_10 = '2026_11_24_000001_create_saas';
    private const LAST_SPRINT_11 = '2026_11_25_000001_create_invoices';
    private const LAST_SPRINT_12 = '2026_11_26_000001_create_members';
    private const LAST_SPRINT_13 = '2026_11_27_000001_cleanup_features';
    private const LAST_SPRINT_14 = '2026_12_02_000001_table_parts_and_qr_ordering';
    private const LAST_SPRINT_15 = '2026_12_03_000001_qr_points';
    private const LAST_SPRINT_16 = '2026_12_04_000001_hardware';
    private const LAST_SPRINT_17 = '2026_12_05_000001_locations';
    private const LAST_SPRINT_18 = '2026_12_06_000001_performance';
    private const LAST_SPRINT_19 = '2026_12_10_000001_daily_sales';
    private const LAST_SPRINT_20 = '2026_12_11_000001_backups_monitoring';

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->dropAllTables();
        }
        parent::tearDown();
    }

    public function testUpgradeKeepsDataAndAddsCatalogPermissionsToStandardRolesOnly(): void
    {
        $this->dropAllTables();
        $dir = dirname(__DIR__, 2) . '/database/migrations';
        $all = Migrator::discover($dir);
        $sprint1 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_1) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint2 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_1) > 0 && strcmp($v, self::LAST_SPRINT_2) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint3 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_2) > 0 && strcmp($v, self::LAST_SPRINT_3) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint4 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_3) > 0 && strcmp($v, self::LAST_SPRINT_4) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint5 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_4) > 0 && strcmp($v, self::LAST_SPRINT_5) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint7 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_5) > 0 && strcmp($v, self::LAST_SPRINT_7) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint8 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_7) > 0 && strcmp($v, self::LAST_SPRINT_8) <= 0, ARRAY_FILTER_USE_KEY);
        $live = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_8) > 0 && strcmp($v, self::LAST_LIVE) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint9 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_LIVE) > 0 && strcmp($v, self::LAST_SPRINT_9) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint10 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_9) > 0 && strcmp($v, self::LAST_SPRINT_10) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint11 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_10) > 0 && strcmp($v, self::LAST_SPRINT_11) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint12 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_11) > 0 && strcmp($v, self::LAST_SPRINT_12) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint13 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_12) > 0 && strcmp($v, self::LAST_SPRINT_13) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint14 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_13) > 0 && strcmp($v, self::LAST_SPRINT_14) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint15 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_14) > 0 && strcmp($v, self::LAST_SPRINT_15) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint16 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_15) > 0 && strcmp($v, self::LAST_SPRINT_16) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint17 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_16) > 0 && strcmp($v, self::LAST_SPRINT_17) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint18 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_17) > 0 && strcmp($v, self::LAST_SPRINT_18) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint19 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_18) > 0 && strcmp($v, self::LAST_SPRINT_19) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint20 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_19) > 0 && strcmp($v, self::LAST_SPRINT_20) <= 0, ARRAY_FILTER_USE_KEY);
        $sprint21 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_20) > 0, ARRAY_FILTER_USE_KEY);
        self::assertCount(1, $sprint5);
        self::assertCount(1, $sprint7);
        self::assertCount(1, $sprint8);
        self::assertCount(1, $live);
        self::assertCount(1, $sprint9);
        self::assertCount(1, $sprint10);
        self::assertCount(1, $sprint11);
        self::assertCount(1, $sprint12);
        self::assertCount(1, $sprint13);
        self::assertCount(1, $sprint14);
        self::assertCount(1, $sprint15);
        self::assertCount(1, $sprint16);
        self::assertCount(1, $sprint17);
        self::assertCount(1, $sprint18);
        self::assertCount(1, $sprint19);
        self::assertCount(1, $sprint20);
        self::assertCount(6, $sprint21); // 21A, 21B, 23, 24, 25 en 26
        self::assertCount(5, $sprint4);
        self::assertCount(6, $sprint1);
        self::assertNotEmpty($sprint2);

        $this->runScript(Migrator::buildManualScript($sprint1));
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO POS_organizations (name) VALUES ('Café De Hoek')");
        $pdo->exec("INSERT INTO POS_locations (organization_id, name) VALUES (1, 'Café De Hoek')");
        $pdo->exec("INSERT INTO POS_roles (organization_id, code, name, is_system) VALUES (1,'owner','Eigenaar',1),(1,'manager','Manager',1),(1,'waiter','Bediening',1),(1,'bar','Bar',1),(1,'kitchen','Keuken',1),(1,'runner','Loper',0)");
        $pdo->exec("INSERT INTO POS_role_permissions VALUES (1,'organization.manage'),(2,'users.manage'),(3,'pos.access'),(4,'pos.access'),(5,'kds.access'),(6,'pos.access')");
        $pdo->exec("INSERT INTO POS_users (organization_id, display_name, email) VALUES (1, 'Zoë', 'z@example.test')");

        // Het script dat de opdrachtgever in phpMyAdmin uitvoert.
        $this->runScript(Migrator::buildManualScript($sprint2));

        $migrator = new Migrator($pdo, $dir);
        self::assertSame(array_merge(array_keys($sprint3), array_keys($sprint4), array_keys($sprint5), array_keys($sprint7), array_keys($sprint8), array_keys($live), array_keys($sprint9), array_keys($sprint10), array_keys($sprint11), array_keys($sprint12), array_keys($sprint13), array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()), 'Na de Sprint 2-update staan alleen de latere migraties nog open');

        $perms = [];
        foreach ($pdo->query('SELECT r.code, p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id ORDER BY r.id, p.permission') as $row) {
            $perms[$row['code']][] = $row['permission'];
        }
        self::assertSame(['catalog.availability', 'catalog.manage', 'organization.manage'], $perms['owner']);
        self::assertSame(['catalog.availability', 'catalog.manage', 'users.manage'], $perms['manager']);
        self::assertSame(['pos.access'], $perms['waiter']);
        self::assertSame(['catalog.availability', 'pos.access'], $perms['bar']);
        self::assertSame(['catalog.availability', 'kds.access'], $perms['kitchen']);
        self::assertSame(['pos.access'], $perms['runner'], 'Eigen rol onaangeroerd');

        self::assertSame('Zoë', $pdo->query('SELECT display_name FROM POS_users WHERE id = 1')->fetchColumn(), 'Bestaande gegevens behouden');
        self::assertSame(['Bar', 'Keuken'], $pdo->query('SELECT name FROM POS_production_areas WHERE organization_id = 1 ORDER BY sort_order')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(1, (int) $pdo->query('SELECT catalog_version FROM POS_organizations WHERE id = 1')->fetchColumn());
        self::assertSame(['A' => 2100, 'B' => 1200, 'C' => 600, 'D' => 0], array_map('intval', $pdo->query('SELECT label, rate_basis_points FROM POS_tax_rates ORDER BY label')->fetchAll(\PDO::FETCH_KEY_PAIR)));

        // ---- Sprint 3-update (zoals in phpMyAdmin)
        $pdo->exec("INSERT INTO POS_categories (organization_id, name) VALUES (1, 'Dranken')");
        $this->runScript(Migrator::buildManualScript($sprint3));
        self::assertSame(array_merge(array_keys($sprint4), array_keys($sprint5), array_keys($sprint7), array_keys($sprint8), array_keys($live), array_keys($sprint9), array_keys($sprint10), array_keys($sprint11), array_keys($sprint12), array_keys($sprint13), array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));

        $perms = [];
        foreach ($pdo->query('SELECT r.code, p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id ORDER BY r.id, p.permission') as $row) {
            $perms[$row['code']][] = $row['permission'];
        }
        self::assertSame(['catalog.availability', 'catalog.manage', 'floor.manage', 'kds.bump', 'orders.create', 'orders.void', 'organization.manage'], $perms['owner']);
        self::assertSame(['orders.create', 'pos.access'], $perms['waiter']);
        self::assertSame(['catalog.availability', 'kds.bump', 'orders.create', 'pos.access'], $perms['bar']);
        self::assertSame(['catalog.availability', 'kds.access', 'kds.bump'], $perms['kitchen']);
        self::assertSame(['pos.access'], $perms['runner'], 'Eigen rol ook nu onaangeroerd');
        self::assertSame(['Zaal'], $pdo->query('SELECT name FROM POS_floor_areas WHERE location_id = 1')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame('05:00:00', $pdo->query('SELECT business_day_starts_at FROM POS_locations WHERE id = 1')->fetchColumn());
        self::assertSame('Dranken', $pdo->query('SELECT name FROM POS_categories WHERE id = 1')->fetchColumn(), 'Catalogus blijft behouden');
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_user_mfa')->fetchColumn(), 'Nog niemand heeft MFA: instellen bij volgende aanmelding');

        // ---- Sprint 4-update (afrekenen)
        $this->runScript(Migrator::buildManualScript($sprint4));
        self::assertSame(array_merge(array_keys($sprint5), array_keys($sprint7), array_keys($sprint8), array_keys($live), array_keys($sprint9), array_keys($sprint10), array_keys($sprint11), array_keys($sprint12), array_keys($sprint13), array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        $perms = [];
        foreach ($pdo->query('SELECT r.code, p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id ORDER BY r.id, p.permission') as $row) {
            $perms[$row['code']][] = $row['permission'];
        }
        self::assertSame(['cash.drawer', 'catalog.availability', 'catalog.manage', 'floor.manage', 'kds.bump', 'orders.create', 'orders.discount', 'orders.void',
            'organization.manage', 'payments.refund', 'payments.take', 'reports.close_day', 'reports.view'], $perms['owner']);
        self::assertSame(['orders.create', 'payments.take', 'pos.access'], $perms['waiter']);
        self::assertSame(['cash.drawer', 'catalog.availability', 'kds.bump', 'orders.create', 'payments.take', 'pos.access'], $perms['bar']);
        self::assertSame(['catalog.availability', 'kds.access', 'kds.bump'], $perms['kitchen']);
        self::assertSame(['pos.access'], $perms['runner'], 'Eigen rol blijft onaangeroerd');
        self::assertSame('none', $pdo->query('SELECT fiscal_mode FROM POS_locations WHERE id = 1')->fetchColumn());
        self::assertNull($pdo->query('SELECT merged_into_order_id FROM POS_orders LIMIT 1')->fetchColumn() ?: null, 'Kolom voor samenvoegen bestaat');
        self::assertSame('Dranken', $pdo->query('SELECT name FROM POS_categories WHERE id = 1')->fetchColumn());

        // ---- Sprint 5-update (printen)
        $this->runScript(Migrator::buildManualScript($sprint5));
        self::assertSame(array_merge(array_keys($sprint7), array_keys($sprint8), array_keys($live), array_keys($sprint9), array_keys($sprint10), array_keys($sprint11), array_keys($sprint12), array_keys($sprint13), array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        $owner = $pdo->query("SELECT GROUP_CONCAT(p.permission) FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id WHERE r.code = 'owner'")->fetchColumn();
        self::assertStringContainsString('printers.manage', (string) $owner);
        self::assertSame(['printers.manage'], array_values(array_diff(
            $pdo->query("SELECT p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id WHERE r.code = 'owner'")->fetchAll(\PDO::FETCH_COLUMN),
            $perms['owner'],
        )), 'Alleen printers.manage komt erbij');
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_printers')->fetchColumn());

        // ---- Sprint 7-update (betaalterminal), met een bestaand toestel en ticketbetaling-tabel
        $pdo->exec("INSERT INTO POS_devices (organization_id, location_id, name, type) VALUES (1, 1, 'Kassa', 'tablet')");
        $ownerBefore = $pdo->query("SELECT p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id WHERE r.code = 'owner'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->runScript(Migrator::buildManualScript($sprint7));
        self::assertSame(array_merge(array_keys($sprint8), array_keys($live), array_keys($sprint9), array_keys($sprint10), array_keys($sprint11), array_keys($sprint12), array_keys($sprint13), array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(['terminals.manage'], array_values(array_diff(
            $pdo->query("SELECT p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id WHERE r.code = 'owner'")->fetchAll(\PDO::FETCH_COLUMN),
            $ownerBefore,
        )), 'Alleen terminals.manage komt erbij');
        self::assertNull($pdo->query("SELECT payment_terminal_id FROM POS_devices WHERE name = 'Kassa'")->fetchColumn() ?: null, 'Bestaand toestel zonder terminal');
        self::assertSame(['pos.access'], $pdo->query("SELECT p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id WHERE r.code = 'runner'")->fetchAll(\PDO::FETCH_COLUMN));

        // ---- Sprint 8-update (voorraad, rapporten): bestaande varianten verbruiken 1 stuk
        $pdo->exec("INSERT INTO POS_production_areas (organization_id, name) VALUES (1, 'Extra')");
        $pdo->exec("INSERT INTO POS_products (organization_id, category_id, name, tax_label_eat_in, tax_label_take_away) VALUES (1, 1, 'Pils', 'A', 'A')");
        $pdo->exec("INSERT INTO POS_product_variants (organization_id, product_id, price_cents) VALUES (1, LAST_INSERT_ID(), 330)");
        $before = $pdo->query("SELECT p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id WHERE r.code = 'owner'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->runScript(Migrator::buildManualScript($sprint8));
        self::assertSame(array_merge(array_keys($live), array_keys($sprint9), array_keys($sprint10), array_keys($sprint11), array_keys($sprint12), array_keys($sprint13), array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(['stock.manage'], array_values(array_diff(
            $pdo->query("SELECT p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id WHERE r.code = 'owner'")->fetchAll(\PDO::FETCH_COLUMN), $before,
        )), 'Alleen stock.manage komt erbij');
        self::assertSame(1000, (int) $pdo->query('SELECT stock_factor_milli FROM POS_product_variants LIMIT 1')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_stock_items')->fetchColumn());

        // ---- Live-sprint: bestaande organisatie wordt "niet btw-plichtig", producten naar D, geen nieuwe rechten
        $version = (int) $pdo->query('SELECT catalog_version FROM POS_organizations WHERE id = 1')->fetchColumn();
        $before = $pdo->query('SELECT COUNT(*) FROM POS_role_permissions')->fetchColumn();
        $this->runScript(Migrator::buildManualScript($live));
        self::assertSame(array_merge(array_keys($sprint9), array_keys($sprint10), array_keys($sprint11), array_keys($sprint12), array_keys($sprint13), array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(25, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(['exempt', null], array_values($pdo->query('SELECT vat_regime, receipt_name FROM POS_organizations WHERE id = 1')->fetch(\PDO::FETCH_NUM)));
        self::assertSame(['D', 'D'], $pdo->query("SELECT tax_label_eat_in, tax_label_take_away FROM POS_products WHERE name = 'Pils'")->fetch(\PDO::FETCH_NUM));
        self::assertSame($version + 1, (int) $pdo->query('SELECT catalog_version FROM POS_organizations WHERE id = 1')->fetchColumn());
        self::assertSame($before, $pdo->query('SELECT COUNT(*) FROM POS_role_permissions')->fetchColumn(), 'Geen nieuwe rechten');
        self::assertSame('Zoë', $pdo->query('SELECT display_name FROM POS_users WHERE id = 1')->fetchColumn());

        // ---- Sprint 9: alleen club.manage erbij (eigenaar en manager), standaard-kascategorieën, niets aan bestaande gegevens
        $before = $pdo->query("SELECT r.code, p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id ORDER BY r.id, p.permission")->fetchAll(\PDO::FETCH_NUM);
        $this->runScript(Migrator::buildManualScript($sprint9));
        self::assertSame(array_merge(array_keys($sprint10), array_keys($sprint11), array_keys($sprint12), array_keys($sprint13), array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(26, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        $after = $pdo->query("SELECT r.code, p.permission FROM POS_roles r JOIN POS_role_permissions p ON p.role_id = r.id ORDER BY r.id, p.permission")->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([['owner', 'club.manage'], ['manager', 'club.manage']], array_values(array_udiff($after, $before, static fn (array $a, array $b): int => strcmp(implode('|', $a), implode('|', $b)))));
        self::assertSame(['Aankopen', 'Storting naar de bank', 'Wisselgeld van de bank', 'Onkostenvergoeding', 'Andere'],
            $pdo->query('SELECT name FROM POS_cash_categories WHERE organization_id = 1 ORDER BY sort_order')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([null, 0], array_map(static fn ($v) => $v === null ? null : (int) $v, $pdo->query('SELECT l.token_value_cents, o.member_prices_enabled FROM POS_locations l JOIN POS_organizations o ON o.id = l.organization_id')->fetch(\PDO::FETCH_NUM)));
        self::assertSame([null, null, 0, 0], array_map(static fn ($v) => $v === null ? null : (int) $v, $pdo->query(
            "SELECT v.token_count, v.member_price_cents, p.is_token_card, p.only_in_events FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE p.name = 'Pils'",
        )->fetch(\PDO::FETCH_NUM)), 'Bestaande producten: geen vakjes, geen ledenprijs');

        // ---- Sprint 10: bestaande organisatie wordt "gratis" (van vóór de SaaS-versie), geen nieuwe rechten
        $perms = (int) $pdo->query('SELECT COUNT(*) FROM POS_role_permissions')->fetchColumn();
        $this->runScript(Migrator::buildManualScript($sprint10));
        self::assertSame(27, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame([1, 1, 2000], array_map('intval', $pdo->query('SELECT organization_id, complimentary, price_cents FROM POS_subscriptions')->fetch(\PDO::FETCH_NUM)));
        self::assertSame($perms, (int) $pdo->query('SELECT COUNT(*) FROM POS_role_permissions')->fetchColumn());

        // ---- Sprint 11: facturen; bestaande facturatiegegevens leeg, land BE
        $this->runScript(Migrator::buildManualScript($sprint11));
        self::assertSame(28, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame([null, 'BE'], $pdo->query('SELECT billing_name, billing_country FROM POS_subscriptions')->fetch(\PDO::FETCH_NUM));
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_invoices')->fetchColumn());

        // ---- Sprint 12: leden; bestaande instellingen ongewijzigd, recht members.register alleen voor eigenaar en manager
        $this->runScript(Migrator::buildManualScript($sprint12));
        self::assertSame(29, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(['0', '08-31', '0'], array_map('strval', $pdo->query('SELECT members_required, member_season_end, member_digital_tokens FROM POS_organizations')->fetch(\PDO::FETCH_NUM)));
        self::assertSame(['manager', 'owner'], $pdo->query("SELECT r.code FROM POS_role_permissions p JOIN POS_roles r ON r.id = p.role_id WHERE p.permission = 'members.register' ORDER BY r.code")->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_members')->fetchColumn());

        // ---- Sprint 13: bestaande organisatie: drankkaart en ledenbeheer uit, de rest aan
        $this->runScript(Migrator::buildManualScript($sprint13));
        self::assertSame(array_merge(array_keys($sprint14), array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(30, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(['0', '0', '1', '1'], array_map('strval', $pdo->query('SELECT feature_tokens, feature_members, feature_events, feature_stock FROM POS_organizations')->fetch(\PDO::FETCH_NUM)));
        self::assertNull($pdo->query('SELECT MAX(archived_at) FROM POS_users')->fetchColumn());

        // Sprint 14: tafels splitsen en QR-bestellen. Bestaande bestellingen krijgen deel A; QR staat uit.
        $this->runScript(Migrator::buildManualScript($sprint14));
        self::assertSame(array_merge(array_keys($sprint15), array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(31, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM POS_orders WHERE table_part <> 'A'")->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_locations WHERE qr_ordering_enabled = 1')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_subscriptions WHERE complimentary = 1 AND module_qr_complimentary = 0')->fetchColumn(), 'Gratis = ook de module gratis');

        // Sprint 15: QR-punten zonder tafel.
        $this->runScript(Migrator::buildManualScript($sprint15));
        self::assertSame(array_merge(array_keys($sprint16), array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(32, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_qr_points')->fetchColumn());

        // Sprint 16: hardware en printen zonder pc. Bestaande printers blijven via de print-bridge.
        $this->runScript(Migrator::buildManualScript($sprint16));
        self::assertSame(array_merge(array_keys($sprint17), array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(33, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM POS_printers WHERE driver <> 'bridge'")->fetchColumn());

        // Sprint 17: meerdere vestigingen. Bestaande organisaties: één actieve vestiging, toeslag € 10.
        $this->runScript(Migrator::buildManualScript($sprint17));
        self::assertSame(array_merge(array_keys($sprint18), array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(34, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM POS_locations WHERE status <> 'active' OR closed_at IS NOT NULL")->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_subscriptions WHERE location_price_cents <> 1000 OR locations_complimentary <> 0 OR max_locations IS NOT NULL')->fetchColumn());

        // Sprint 18: alleen twee indexen op de bestelregels; gegevens blijven gelijk.
        $lines = (int) $pdo->query('SELECT COUNT(*) FROM POS_order_lines')->fetchColumn();
        $this->runScript(Migrator::buildManualScript($sprint18));
        self::assertSame(array_merge(array_keys($sprint19), array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(35, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame($lines, (int) $pdo->query('SELECT COUNT(*) FROM POS_order_lines')->fetchColumn());
        self::assertSame(['ix_pos_order_lines_created', 'ix_pos_order_lines_voided'], $pdo->query("SELECT DISTINCT index_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'POS_order_lines' AND index_name IN ('ix_pos_order_lines_created', 'ix_pos_order_lines_voided') ORDER BY index_name")->fetchAll(\PDO::FETCH_COLUMN));

        // Sprint 19: dagtabel van de omzet; leeg na de update, ze vult zich vanzelf.
        $this->runScript(Migrator::buildManualScript($sprint19));
        self::assertSame(array_merge(array_keys($sprint20), array_keys($sprint21)), array_keys($migrator->pending()));
        self::assertSame(36, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_daily_sales')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_daily_product_sales')->fetchColumn());

        // Sprint 20: back-uplijst en foutregister; beide leeg na de update.
        $this->runScript(Migrator::buildManualScript($sprint20));
        self::assertSame(array_keys($sprint21), array_keys($migrator->pending()));
        self::assertSame(37, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_backups')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_error_events')->fetchColumn());

        // Sprint 21A en 21B: offline verkoop; bestaande tickets en toestellen krijgen lege offline-kolommen.
        // Sprint 23: waarborgen; bestaande producten en regels zijn geen waarborg.
        $this->runScript(Migrator::buildManualScript($sprint21));
        self::assertSame([], $migrator->pending());
        self::assertSame(['applied'], array_values(array_unique(array_column($migrator->status(), 'status'))));
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_devices WHERE offline_pending <> 0 OR offline_pending_since IS NOT NULL')->fetchColumn());
        self::assertSame(43, (int) $pdo->query('SELECT COUNT(*) FROM POS_schema_migrations')->fetchColumn());
        // Sprint 26: bestaande kiosken tonen beide betaalwijzen; bestaande regels horen bij geen menu.
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_order_lines WHERE menu_id IS NOT NULL')->fetchColumn());
        // Sprint 25: kiosk; bestaande producten staan niet op de kiosk en bevatten (nog) geen alcohol-vlag.
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_products WHERE on_kiosk <> 0 OR contains_alcohol <> 0')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_users WHERE is_system <> 0')->fetchColumn());
        // Sprint 24: kalenderjaar en standaardrubrieken voor bestaande zaken.
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_organizations WHERE fiscal_year_start_month <> 1')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_categories WHERE annual_heading IS NOT NULL')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_products WHERE is_deposit <> 0')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_order_lines WHERE is_deposit <> 0')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_product_variants WHERE deposit_variant_id IS NOT NULL')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_deposit_returns')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_offline_issues')->fetchColumn());
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM POS_tickets WHERE offline_ref IS NOT NULL OR sold_at IS NOT NULL OR offline_flags IS NOT NULL')->fetchColumn());
    }

    private function runScript(string $sql): void
    {
        foreach (SqlSplitter::split($sql) as $statement) {
            $this->db->pdo()->exec($statement);
        }
    }
}
