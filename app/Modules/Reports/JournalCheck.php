<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Core\Database\Database;
use App\Modules\Fiscal\FiscalJournal;
use App\Modules\Payments\TicketRepository;

/**
 * Controle van het financieel journaal: de hashketen én de brontabellen (tickets, Z-rapporten)
 * worden vergeleken met wat bij de registratie in het journaal kwam.
 */
final class JournalCheck
{
    /** Sprint 18 (P3): zoveel tickets per keer uit de brontabellen lezen. */
    private const BATCH = 500;

    public function __construct(
        private FiscalJournal $journal,
        private TicketRepository $tickets,
        private ReportService $reports,
        private Database $db,
    ) {
    }

    /** @return array<string, mixed> */
    public function run(int $org, int $locationId, int $fromSeq, int $limit = 1000): array
    {
        // Sprint 18 (P3): de tickets van dit stuk journaal per 500 tegelijk inlezen in plaats van
        // vier à vijf query's per ticket (een maandarchief deed er zo 12 453).
        $ids = array_map('intval', $this->db->query(
            "SELECT entity_id FROM POS_fiscal_journal WHERE location_id = ? AND seq >= ? AND seq < ? AND type LIKE 'ticket.%' AND entity_id IS NOT NULL ORDER BY seq",
            [$locationId, max(1, $fromSeq), max(1, $fromSeq) + max(1, min($limit, 5000))],
        )->fetchAll(\PDO::FETCH_COLUMN));
        $position = array_flip($ids);
        $cache = [];

        return $this->journal->verify($org, $locationId, $fromSeq, $limit, function (string $type, ?int $entityId) use ($org, $ids, $position, &$cache): ?array {
            if ($entityId === null) {
                return null;
            }
            if (str_starts_with($type, 'ticket.')) {
                if (!array_key_exists($entityId, $cache) && isset($position[$entityId])) {
                    $batch = array_slice($ids, $position[$entityId], self::BATCH);
                    $cache = array_fill_keys($batch, null);
                    foreach ($this->tickets->journalPayloads($org, $batch) as $id => $payload) {
                        $cache[$id] = $payload;
                    }
                }
                if (array_key_exists($entityId, $cache)) {
                    return $cache[$entityId] ?? ['missing' => true];
                }

                return $this->tickets->journalPayload($org, $entityId) ?? ['missing' => true];
            }
            if ($type === 'report.z') {
                return $this->reports->journalPayload($org, $entityId) ?? ['missing' => true];
            }

            return null; // ladebewegingen: alleen de keten
        });
    }
}
