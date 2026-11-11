<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\Database;
use App\Core\Database\DatabaseConnectionException;

final class DatabaseConnectionTest extends DatabaseTestCase
{
    public function testConnectsWithSafeSessionSettings(): void
    {
        self::assertTrue($this->db->ping());

        $row = $this->db->query('SELECT @@character_set_connection AS cs, @@collation_connection AS col, @@session.time_zone AS tz, @@session.sql_mode AS mode')->fetch();
        self::assertSame('utf8mb4', $row['cs']);
        self::assertSame('utf8mb4_unicode_ci', $row['col']);
        self::assertSame('+00:00', $row['tz']);
        self::assertStringContainsString('STRICT_TRANS_TABLES', $row['mode']);
    }

    public function testPreparedStatementsWithParameters(): void
    {
        self::assertSame('Café ☕', $this->db->query('SELECT ? AS v', ['Café ☕'])->fetchColumn());
        self::assertSame(5, (int) $this->db->query('SELECT :n + 0 AS v', ['n' => 5])->fetchColumn());
        // Een injectiepoging blijft een gewone string.
        self::assertSame("1' OR '1'='1", $this->db->query('SELECT ? AS v', ["1' OR '1'='1"])->fetchColumn());
    }

    public function testInnoDbAndUtf8mb4Available(): void
    {
        $engines = $this->db->query("SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'")->fetchColumn();
        self::assertContains($engines, ['YES', 'DEFAULT']);
        $charset = $this->db->query("SELECT COUNT(*) FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = 'utf8mb4'")->fetchColumn();
        self::assertSame(1, (int) $charset);
    }

    public function testConnectionFailureDoesNotExposeCredentials(): void
    {
        $db = new Database(['host' => '127.0.0.1', 'port' => 1, 'database' => 'x', 'username' => 'geheime_gebruiker', 'password' => 'geheim_ww', 'timeout' => 1]);
        try {
            $db->pdo();
            self::fail('Verwachtte verbindingsfout');
        } catch (DatabaseConnectionException $e) {
            self::assertStringNotContainsString('geheim', $e->getMessage());
            self::assertStringNotContainsString('127.0.0.1', $e->getMessage());
        }
    }
}
