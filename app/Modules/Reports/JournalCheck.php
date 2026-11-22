<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Modules\Fiscal\FiscalJournal;
use App\Modules\Payments\TicketRepository;

/**
 * Controle van het financieel journaal: de hashketen én de brontabellen (tickets, Z-rapporten)
 * worden vergeleken met wat bij de registratie in het journaal kwam.
 */
final class JournalCheck
{
    public function __construct(
        private FiscalJournal $journal,
        private TicketRepository $tickets,
        private ReportService $reports,
    ) {
    }

    /** @return array<string, mixed> */
    public function run(int $org, int $locationId, int $fromSeq, int $limit = 1000): array
    {
        return $this->journal->verify($org, $locationId, $fromSeq, $limit, function (string $type, ?int $entityId) use ($org): ?array {
            if ($entityId === null) {
                return null;
            }
            if (str_starts_with($type, 'ticket.')) {
                return $this->tickets->journalPayload($org, $entityId) ?? ['missing' => true];
            }
            if ($type === 'report.z') {
                return $this->reports->journalPayload($org, $entityId) ?? ['missing' => true];
            }

            return null; // ladebewegingen: alleen de keten
        });
    }
}
