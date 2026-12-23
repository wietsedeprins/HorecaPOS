<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Database\Database;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/** Stresstest-bevinding: een deadlock (1213) wordt opnieuw geprobeerd, maar alleen als de aanroeper dat vraagt. */
final class TransactionRetryTest extends TestCase
{
    private Database $db;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (n INTEGER)');
        $this->db = Database::fromPdo($pdo);
    }

    private static function deadlock(): PDOException
    {
        $e = new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found');
        $e->errorInfo = ['40001', 1213, 'Deadlock found when trying to get lock'];

        return $e;
    }

    public function testRetriesDeadlockAndKeepsOnlyTheLastAttempt(): void
    {
        $calls = 0;
        $result = $this->db->transaction(function (PDO $pdo) use (&$calls): string {
            $calls++;
            $pdo->exec('INSERT INTO t (n) VALUES (' . $calls . ')');
            if ($calls < 3) {
                throw self::deadlock();
            }

            return 'ok';
        }, 3);

        self::assertSame(['ok', 3], [$result, $calls]);
        self::assertSame([[3]], $this->db->query('SELECT n FROM t')->fetchAll(PDO::FETCH_NUM), 'Mislukte pogingen zijn teruggedraaid');
    }

    public function testWithoutRetriesTheDeadlockIsThrown(): void
    {
        $calls = 0;
        try {
            $this->db->transaction(function () use (&$calls): void {
                $calls++;
                throw self::deadlock();
            });
            self::fail('Deadlock verwacht');
        } catch (PDOException) {
        }
        self::assertSame(1, $calls, 'Standaard geen herhaling (bv. terugbetalen op de kaart)');
    }

    public function testGivesUpAfterTheLimitAndNeverRetriesOtherErrors(): void
    {
        $calls = 0;
        try {
            $this->db->transaction(function () use (&$calls): void {
                $calls++;
                throw self::deadlock();
            }, 2);
        } catch (PDOException) {
        }
        self::assertSame(3, $calls, '1 + 2 herhalingen');

        $calls = 0;
        try {
            $this->db->transaction(function () use (&$calls): void {
                $calls++;
                $e = new PDOException('Duplicate entry');
                $e->errorInfo = ['23000', 1062, 'Duplicate entry'];
                throw $e;
            }, 3);
        } catch (PDOException) {
        }
        self::assertSame(1, $calls, 'Dubbele sleutel is geen deadlock');
    }
}
