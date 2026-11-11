<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Database\SqlSplitter;
use PHPUnit\Framework\TestCase;

final class SqlSplitterTest extends TestCase
{
    public function testSplitsStatementsAndIgnoresCommentsAndQuotedSemicolons(): void
    {
        $sql = <<<'SQL'
            -- commentaar; met puntkomma
            CREATE TABLE a (id INT); # ook commentaar;
            /* blok; commentaar */
            INSERT INTO a VALUES ('x;y'), ("it''s; \"ok\"");
            UPDATE `we;ird` SET b = 'O''Brien;';
            SQL;

        self::assertSame([
            'CREATE TABLE a (id INT)',
            "INSERT INTO a VALUES ('x;y'), (\"it''s; \\\"ok\\\"\")",
            "UPDATE `we;ird` SET b = 'O''Brien;'",
        ], SqlSplitter::split($sql));
    }

    public function testFirstMigrationIsASingleStatement(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/database/migrations/*.sql') ?: [];
        self::assertNotEmpty($files);
        $statements = SqlSplitter::split((string) file_get_contents($files[0]));

        self::assertCount(1, $statements);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS POS_schema_migrations', $statements[0]);
        self::assertStringContainsString('ENGINE=InnoDB', $statements[0]);
        self::assertStringContainsString('utf8mb4', $statements[0]);
    }
}
