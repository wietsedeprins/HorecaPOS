<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Migrator;
use App\Core\Database\SqlSplitter;

/**
 * Bootst de productie-update na: database op Sprint 1 met een bestaande zaak (rollen zonder
 * catalogusrechten, plus een eigen rol), daarna het phpMyAdmin-script met alleen de nieuwe migraties.
 */
final class UpgradeSprint2Test extends DatabaseTestCase
{
    private const LAST_SPRINT_1 = '2026_11_11_000006_create_auth_throttle';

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
        $sprint2 = array_filter($all, static fn (string $v): bool => strcmp($v, self::LAST_SPRINT_1) > 0, ARRAY_FILTER_USE_KEY);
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
        self::assertSame([], $migrator->pending());
        self::assertSame(['applied'], array_values(array_unique(array_column($migrator->status(), 'status'))));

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
    }

    private function runScript(string $sql): void
    {
        foreach (SqlSplitter::split($sql) as $statement) {
            $this->db->pdo()->exec($statement);
        }
    }
}
