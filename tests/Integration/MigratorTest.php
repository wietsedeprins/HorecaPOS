<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Migrator;
use App\Core\Database\SqlSplitter;
use RuntimeException;

final class MigratorTest extends DatabaseTestCase
{
    private const FIRST = '2026_11_11_000001_create_schema_migrations';

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dropAllTables();
        // Mechaniek testen met alleen de registratiemigratie + eigen testmigraties.
        $this->tmpDir = sys_get_temp_dir() . '/horecapos-migrations-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir);
        copy(dirname(__DIR__, 2) . '/database/migrations/' . self::FIRST . '.sql', $this->tmpDir . '/' . self::FIRST . '.sql');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->dropAllTables();
        }
        if (isset($this->tmpDir)) {
            array_map('unlink', glob($this->tmpDir . '/*') ?: []);
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    public function testRunsAllProjectMigrationsWithPrefixInnoDbAndUtf8mb4(): void
    {
        $migrator = new Migrator($this->db->pdo(), dirname(__DIR__, 2) . '/database/migrations');
        self::assertFalse($migrator->registryExists());

        $done = $migrator->migrate();
        self::assertSame(array_keys($migrator->available()), $done);
        self::assertSame(self::FIRST, $done[0]);
        self::assertSame([], $migrator->pending());
        self::assertSame([], $migrator->migrate(), 'Tweede run is idempotent');

        $tables = $this->db->query(
            "SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME"
        )->fetchAll();
        $names = array_column($tables, 'TABLE_NAME');
        foreach (['POS_schema_migrations', 'POS_organizations', 'POS_locations', 'POS_users', 'POS_roles',
            'POS_role_permissions', 'POS_user_location_roles', 'POS_devices', 'POS_audit_log', 'POS_auth_throttle',
            'POS_tax_rates', 'POS_production_areas', 'POS_categories', 'POS_products', 'POS_product_variants', 'POS_variant_location_settings',
            'POS_modifier_groups', 'POS_modifiers', 'POS_product_modifier_groups', 'POS_product_allergens', 'POS_modifier_allergens'] as $expected) {
            self::assertContains($expected, $names);
        }
        foreach ($tables as $table) {
            self::assertStringStartsWith('POS_', $table['TABLE_NAME'], 'Elke tabel heeft het voorvoegsel POS_');
            self::assertSame('InnoDB', $table['ENGINE'], $table['TABLE_NAME']);
            self::assertSame('utf8mb4_unicode_ci', $table['TABLE_COLLATION'], $table['TABLE_NAME']);
        }

        $row = $this->db->query('SELECT batch, applied_by, CHAR_LENGTH(checksum) AS len FROM POS_schema_migrations ORDER BY id LIMIT 1')->fetch();
        self::assertSame(1, (int) $row['batch']);
        self::assertSame('cli', $row['applied_by']);
        self::assertSame(64, (int) $row['len']);
    }

    public function testNewMigrationGetsNextBatchAndModifiedMigrationIsDetected(): void
    {
        $migrator = new Migrator($this->db->pdo(), $this->tmpDir);
        $migrator->migrate();

        $file = $this->tmpDir . '/2099_01_01_000001_test_items.sql';
        file_put_contents($file, "CREATE TABLE migrator_test_items (id INT PRIMARY KEY) ENGINE=InnoDB;\nINSERT INTO migrator_test_items VALUES (1);\n");
        self::assertSame(['2099_01_01_000001_test_items'], $migrator->migrate());
        self::assertSame(2, (int) $this->db->query("SELECT batch FROM POS_schema_migrations WHERE version = '2099_01_01_000001_test_items'")->fetchColumn());

        // Achteraf wijzigen van een uitgevoerde migratie moet geblokkeerd worden.
        file_put_contents($file, "-- gewijzigd\n", FILE_APPEND);
        $statuses = array_column($migrator->status(), 'status', 'version');
        self::assertSame('modified', $statuses['2099_01_01_000001_test_items']);

        file_put_contents($this->tmpDir . '/2099_01_01_000002_more.sql', "SELECT 1;\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('integriteit');
        $migrator->migrate();
    }

    public function testManualScriptForAllProjectMigrationsIsExecutableAndRegisters(): void
    {
        $dir = dirname(__DIR__, 2) . '/database/migrations';
        $script = Migrator::buildManualScript(Migrator::discover($dir));
        self::assertStringContainsString("'manual'", $script);
        self::assertStringContainsString("SET time_zone = '+00:00'", $script);
        self::assertStringContainsString('SET NAMES utf8mb4', $script);

        // Simuleer phpMyAdmin: voer elk statement uit op één verbinding.
        foreach (SqlSplitter::split($script) as $statement) {
            $this->db->pdo()->exec($statement);
        }

        $migrator = new Migrator($this->db->pdo(), $dir);
        self::assertSame([], $migrator->pending());
        self::assertSame(['applied'], array_values(array_unique(array_column($migrator->status(), 'status'))));
    }

    public function testRejectsInvalidMigrationFilename(): void
    {
        file_put_contents($this->tmpDir . '/bad name.sql', 'SELECT 1;');
        $this->expectException(RuntimeException::class);
        (new Migrator($this->db->pdo(), $this->tmpDir))->available();
    }
}
