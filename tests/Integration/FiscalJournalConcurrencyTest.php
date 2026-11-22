<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Clock\FixedClock;
use App\Core\Database\Database;
use App\Modules\Fiscal\FiscalJournal;

/**
 * Twee kassa's die tegelijk afrekenen: de journaalkop van de vestiging wordt vergrendeld, dus de
 * tweede wacht tot de eerste klaar is. Zo ontstaan geen dubbele volgnummers of een gevorkte keten.
 */
final class FiscalJournalConcurrencyTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFresh();
        $this->db->pdo()->exec("INSERT INTO POS_organizations (name) VALUES ('Café De Hoek')");
        $this->db->pdo()->exec("INSERT INTO POS_locations (organization_id, name) VALUES (1, 'Café De Hoek')");
    }

    protected function tearDown(): void
    {
        $this->dropAllTables();
        parent::tearDown();
    }

    public function testSecondWriterWaitsForTheFirstAndChainStaysLinear(): void
    {
        $clock = new FixedClock();
        $a = new FiscalJournal($this->db, $clock);
        $otherDb = new Database(self::testDatabaseConfig());
        $b = new FiscalJournal($otherDb, $clock);
        $otherDb->pdo()->exec('SET SESSION innodb_lock_wait_timeout = 1');

        // Eerste toestel begint (journaalkop vergrendeld)...
        $this->db->pdo()->beginTransaction();
        $posA = $a->reserve(1, 1);
        self::assertSame(1, $posA['seq']);

        // ...het tweede toestel moet wachten (hier: geeft na 1 s op).
        $otherDb->pdo()->beginTransaction();
        try {
            $b->reserve(1, 1);
            self::fail('Tweede toestel kreeg de journaalkop terwijl het eerste nog bezig was');
        } catch (\PDOException $e) {
            self::assertStringContainsString('1205', $e->getMessage(), 'Lock wait timeout');
        }
        $otherDb->pdo()->rollBack();

        $a->append($posA, 'ticket.sale', 1, ['n' => 1]);
        $this->db->pdo()->commit();

        // Nu krijgt het tweede toestel de volgende positie, gekoppeld aan de eerste.
        $otherDb->pdo()->beginTransaction();
        $posB = $b->reserve(1, 1);
        $b->append($posB, 'ticket.sale', 2, ['n' => 2]);
        $otherDb->pdo()->commit();
        self::assertSame(2, $posB['seq']);
        self::assertSame($this->db->query('SELECT hash FROM POS_fiscal_journal WHERE seq = 1')->fetchColumn(), $posB['prev_hash']);
        self::assertSame('intact', $a->verify(1, 1)['status']);
    }

    public function testReserveOutsideTransactionIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        (new FiscalJournal($this->db, new FixedClock()))->reserve(1, 1);
    }
}
