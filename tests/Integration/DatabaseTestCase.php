<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Database;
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
}
