<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Migrator;
use RuntimeException;

final class MigratorTest extends DatabaseTestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->pdo()->exec('DROP TABLE IF EXISTS schema_migrations, migrator_test_items');
        $this->tmpDir = sys_get_temp_dir() . '/horecapos-migrations-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir);
        foreach (glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [] as $file) {
            copy($file, $this->tmpDir . '/' . basename($file));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->pdo()->exec('DROP TABLE IF EXISTS schema_migrations, migrator_test_items');
        }
        if (isset($this->tmpDir)) {
            array_map('unlink', glob($this->tmpDir . '/*') ?: []);
            @rmdir($this->tmpDir);
        }
        parent::tearDown();
    }

    public function testRunsProjectMigrationsAndRegistersThem(): void
    {
        $migrator = new Migrator($this->db->pdo(), dirname(__DIR__, 2) . '/database/migrations');
        self::assertFalse($migrator->registryExists());

        $done = $migrator->migrate();
        self::assertSame(['2026_11_11_000001_create_schema_migrations'], $done);
        self::assertTrue($migrator->registryExists());
        self::assertSame([], $migrator->pending());
        self::assertSame([], $migrator->migrate(), 'Tweede run is idempotent');

        $table = $this->db->query("SELECT ENGINE, TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'schema_migrations'")->fetch();
        self::assertSame('InnoDB', $table['ENGINE']);
        self::assertSame('utf8mb4_unicode_ci', $table['TABLE_COLLATION']);

        $row = $this->db->query('SELECT batch, applied_by, CHAR_LENGTH(checksum) AS len FROM schema_migrations')->fetch();
        self::assertSame(1, (int) $row['batch']);
        self::assertSame('cli', $row['applied_by']);
        self::assertSame(64, (int) $row['len']);
    }

    public function testNewMigrationGetsNextBatchAndModifiedMigrationIsDetected(): void
    {
        $migrator = new Migrator($this->db->pdo(), $this->tmpDir);
        $migrator->migrate();

        file_put_contents($this->tmpDir . '/2026_11_11_000002_test_items.sql', "CREATE TABLE migrator_test_items (id INT PRIMARY KEY) ENGINE=InnoDB;\nINSERT INTO migrator_test_items VALUES (1);\n");
        self::assertSame(['2026_11_11_000002_test_items'], $migrator->migrate());
        self::assertSame(2, (int) $this->db->query("SELECT batch FROM schema_migrations WHERE version = '2026_11_11_000002_test_items'")->fetchColumn());

        // Achteraf wijzigen van een uitgevoerde migratie moet geblokkeerd worden.
        file_put_contents($this->tmpDir . '/2026_11_11_000002_test_items.sql', "-- gewijzigd\n", FILE_APPEND);
        $statuses = array_column($migrator->status(), 'status', 'version');
        self::assertSame('modified', $statuses['2026_11_11_000002_test_items']);

        file_put_contents($this->tmpDir . '/2026_11_11_000003_more.sql', "SELECT 1;\n");
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('integriteit');
        $migrator->migrate();
    }

    public function testManualScriptIsExecutableAndRegisters(): void
    {
        $script = Migrator::buildManualScript(Migrator::discover($this->tmpDir));
        self::assertStringContainsString("'manual'", $script);

        // Simuleer phpMyAdmin: voer elk statement uit.
        foreach (\App\Core\Database\SqlSplitter::split($script) as $statement) {
            $this->db->pdo()->exec($statement);
        }

        $migrator = new Migrator($this->db->pdo(), $this->tmpDir);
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
