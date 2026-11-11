<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Database;
use App\Core\Database\Migrator;
use Tests\TestCase;

/**
 * Basis voor tests tegen een echte MariaDB/MySQL-testdatabase.
 * Wordt overgeslagen als TEST_DB_DATABASE niet gezet is.
 * Gebruik NOOIT een productiedatabase: deze tests verwijderen tabellen.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected Database $db;

    protected function setUp(): void
    {
        parent::setUp();
        $config = self::testDatabaseConfig();
        if ($config === null) {
            self::markTestSkipped('Geen testdatabase geconfigureerd (TEST_DB_DATABASE).');
        }
        $this->db = new Database($config);
    }

    /** Verwijdert alle POS_-tabellen en testtabellen uit de testdatabase. */
    protected function dropAllTables(): void
    {
        $pdo = $this->db->pdo();
        $tables = $pdo->query(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() "
            . "AND (TABLE_NAME LIKE 'POS\\_%' OR TABLE_NAME LIKE 'migrator\\_test\\_%')"
        )->fetchAll(\PDO::FETCH_COLUMN);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $table) {
            $pdo->exec('DROP TABLE `' . str_replace('`', '', (string) $table) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** Zorgt voor een volledig gemigreerd schema (één keer per testklasse is genoeg, maar idempotent). */
    protected function migrateFresh(): void
    {
        $this->dropAllTables();
        (new Migrator($this->db->pdo(), dirname(__DIR__, 2) . '/database/migrations'))->migrate();
    }
}
