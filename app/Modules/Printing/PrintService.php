<?php

declare(strict_types=1);

namespace App\Modules\Printing;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Modules\Audit\AuditLogger;
use App\Modules\Orders\OrderRepository;
use App\Modules\Organization\OrganizationRepository;

/**
 * Printjobs aanmaken (keuken, annulering, ticket, rapport, lade, test) en uitleveren aan de
 * lokale print-bridge. Minstens één keer geprint (F7): een claim verloopt na LEASE seconden.
 */
final class PrintService
{
    public const LEASE = 30;
    public const FAILOVER_AFTER = 120;
    public const MAX_ATTEMPTS = 10;
    public const STALE_AFTER = 60;
    public const RETENTION_DAYS = 14;

    public function __construct(
        private Database $db,
        private PrintRepository $repo,
        private OrderRepository $orders,
        private OrganizationRepository $organizations,
        private AuditLogger $audit,
    ) {
    }

    // ---------------------------------------------------------------- keuken

    /** Keukenbon voor een verzending, als de afdeling naar een printer gaat (F4). */
    public function kitchenSend(int $org, int $locationId, int $sendId, ?string $staffName, ?int $userId, bool $copy = false): ?int
    {
        $s = $this->sendData($org, $sendId);
        if ($s === null || $s['production_area_id'] === null) {
            return null;
        }
        $printer = $this->areaPrinter($org, (int) $s['production_area_id'], $copy);
        if ($printer === null) {
            return null;
        }
        $s['staff'] = $staffName;
        $s['lines'] = array_values(array_filter($s['lines'], static fn (array $l): bool => !$l['voided']));
        if ($s['lines'] === []) {
            return null;
        }

        return $this->enqueue($org, $locationId, $printer, 'kitchen', 'order_send', $sendId, $copy, $userId,
            fn (Layouts $l, int $job): string => $l->kitchen($s, $job, $copy));
    }

    /**
     * Annuleringsbon(nen) voor geannuleerde regels, per verzending (zelfde printer als de bon).
     *
     * @param list<int> $lineIds
     */
    public function voids(int $org, int $locationId, array $lineIds, string $reason, ?string $staffName, ?int $userId): void
    {
        $bySend = [];
        foreach ($this->orders->linesFor($org, 'l.id IN (' . implode(',', array_fill(0, count($lineIds), '?')) . ')', $lineIds ?: [0]) as $l) {
            $bySend[$l['send_id']][] = $l;
        }
        foreach ($bySend as $sendId => $lines) {
            $s = $this->sendData($org, (int) $sendId);
            if ($s === null || $s['production_area_id'] === null) {
                continue;
            }
            $printer = $this->areaPrinter($org, (int) $s['production_area_id'], false);
            if ($printer === null) {
                continue;
            }
            $s['lines'] = array_map(static fn (array $l): array => ['quantity' => $l['quantity'], 'name' => trim($l['product_name'] . ' ' . ($l['variant_name'] ?? ''))], $lines);
            $s += ['reason' => $reason, 'staff' => $staffName, 'at' => $this->repo->now()];
            $this->enqueue($org, $locationId, $printer, 'void', 'order_send', (int) $sendId, false, $userId,
                fn (Layouts $l, int $job): string => $l->void($s, $job));
        }
    }

    // ---------------------------------------------------------------- kassa

    /** Bonprinter van dit toestel, of 409 als er geen is (de kassa drukt dan via de browser af). */
    public function devicePrinter(array $device, bool $required = true): ?array
    {
        $route = $this->repo->deviceRoute($device['organization_id'], $device['id']);
        $printer = $route !== null && $route['printer_id'] !== null ? $this->repo->printer($device['organization_id'], $route['printer_id']) : null;
        if ($printer === null || !$printer['is_active']) {
            if ($required) {
                throw HttpException::conflict('no_printer', 'Dit toestel heeft geen bonprinter. Druk af via de browser of stel een printer in (Beheer → Toestellen → Printers).');
            }

            return null;
        }

        return $printer + ['auto' => $route['mode'] === 'auto'];
    }

    /** @param array<string, mixed> $ticket TicketView */
    public function receipt(array $device, array $staff, array $ticket, bool $copy, bool $kickDrawer = false): int
    {
        $printer = $this->devicePrinter($device);
        $kick = $kickDrawer && $printer['has_drawer'];
        $job = $this->enqueue($device['organization_id'], $device['location_id'], $printer, 'receipt', 'ticket', $ticket['id'], $copy, $staff['id'],
            fn (Layouts $l, int $id): string => $l->receipt($ticket, $id, $copy, $kick));
        if ($copy) {
            $this->audit->record($device['organization_id'], 'print.reprint', $device['location_id'], $staff['id'], $device['id'], 'ticket', $ticket['id'], ['number' => $ticket['number'], 'type' => $ticket['type']]);
        }

        return $job;
    }

    /**
     * Na afrekenen: automatisch ticket (F5) en/of lade open bij cash (F6).
     *
     * @param array<string, mixed> $ticket TicketView
     * @return array{printed: bool, drawer: bool}
     */
    public function afterPayment(array $device, array $staff, array $ticket): array
    {
        $printer = $this->devicePrinter($device, false);
        if ($printer === null) {
            return ['printed' => false, 'drawer' => false];
        }
        $cash = array_filter($ticket['payments'], static fn (array $p): bool => $p['method'] === 'cash' && $p['amount_cents'] > 0) !== [];
        $kick = $cash && $printer['has_drawer'];
        if ($printer['auto']) {
            $this->receipt($device, $staff, $ticket, false, $kick);

            return ['printed' => true, 'drawer' => $kick];
        }
        if ($kick) {
            $this->drawer($device, $staff, 'ticket', $ticket['id']);
        }

        return ['printed' => false, 'drawer' => $kick];
    }

    /** Kassalade openen via de bonprinter (F6). Geeft false als de printer geen lade heeft. */
    public function drawer(array $device, array $staff, ?string $sourceType = null, ?int $sourceId = null): bool
    {
        $printer = $this->devicePrinter($device, false);
        if ($printer === null || !$printer['has_drawer']) {
            return false;
        }
        $this->enqueue($device['organization_id'], $device['location_id'], $printer, 'drawer', $sourceType, $sourceId, false, $staff['id'],
            static fn (): string => Layouts::drawerOnly());

        return true;
    }

    /** @param array<string, mixed> $report X- of Z-rapport */
    public function report(array $device, array $staff, array $report): int
    {
        $printer = $this->devicePrinter($device);

        return $this->enqueue($device['organization_id'], $device['location_id'], $printer, 'report', $report['kind'] === 'Z' ? 'z_report' : null, $report['id'] ?? null, false, $staff['id'],
            fn (Layouts $l, int $id): string => $l->report($report, $id));
    }

    /** Keukenbon opnieuw afdrukken (KOPIE). */
    public function reprintSend(array $device, array $staff, int $sendId): int
    {
        $send = $this->orders->findSend($device['organization_id'], $sendId);
        if ($send === null || (int) $send['location_id'] !== $device['location_id']) {
            throw HttpException::notFound();
        }
        $job = $this->kitchenSend($device['organization_id'], $device['location_id'], $sendId, $staff['display_name'] ?? null, $staff['id'], true);
        if ($job === null) {
            throw HttpException::conflict('no_printer', 'Voor deze afdeling is geen printer ingesteld.');
        }
        $this->audit->record($device['organization_id'], 'print.reprint', $device['location_id'], $staff['id'], $device['id'], 'order_send', $sendId);

        return $job;
    }

    public function test(int $org, int $printerId, int $userId): int
    {
        $printer = $this->repo->printer($org, $printerId);
        if ($printer === null) {
            throw HttpException::notFound();
        }

        return $this->enqueue($org, $printer['location_id'], $printer, 'test', null, null, false, $userId,
            fn (Layouts $l, int $id): string => $l->test($printer['name'], $id, $printer['has_drawer']));
    }

    /** @return list<array<string, mixed>> printers met een probleem, voor een melding op kassa en keukenscherm (F8) */
    public function problems(int $org, int $locationId): array
    {
        $out = [];
        $now = strtotime($this->repo->now() . ' UTC');
        foreach ($this->repo->queueSummary($org, $locationId) as $p) {
            if (!(bool) $p['is_active']) {
                continue;
            }
            $waiting = (int) $p['waiting'];
            $failed = (int) $p['failed'];
            $oldest = $p['oldest'] !== null ? $now - strtotime($p['oldest'] . ' UTC') : 0;
            $seen = $p['last_seen_at'] !== null ? $now - strtotime($p['last_seen_at'] . ' UTC') : null;
            $stuck = $waiting > 0 && $oldest > 20;
            $offline = $seen === null || $seen > self::STALE_AFTER;
            if ($failed > 0 || $stuck || ($offline && $waiting > 0)) {
                $out[] = [
                    'printer_id' => (int) $p['id'], 'name' => $p['name'], 'waiting' => $waiting, 'failed' => $failed,
                    'oldest_seconds' => $oldest, 'last_seen_seconds' => $seen, 'error' => $p['last_error'],
                ];
            }
        }

        return $out;
    }

    public function retry(int $org, int $locationId, int $printerId): int
    {
        $printer = $this->repo->printer($org, $printerId);
        if ($printer === null || $printer['location_id'] !== $locationId) {
            throw HttpException::notFound();
        }

        return $this->repo->retryFailed($org, $printerId);
    }

    // ---------------------------------------------------------------- bridge

    /**
     * De bridge vraagt om werk. Verwerkt eerst de status per printer, geeft verlopen claims vrij,
     * wijkt zo nodig uit naar reserveprinters en claimt dan maximaal 5 jobs.
     *
     * @param array<int|string, mixed> $statuses printer_id => ['ok' => bool, 'error' => ?string]
     * @return array{printers: list<array<string, mixed>>, jobs: list<array<string, mixed>>, poll_seconds: int}
     */
    public function poll(array $bridge, array $statuses): array
    {
        $org = $bridge['organization_id'];
        $printers = $this->repo->printersForBridge($org, $bridge['id']);
        $ids = array_column($printers, 'id');
        foreach ($statuses as $id => $st) {
            if (in_array((int) $id, $ids, true) && is_array($st)) {
                $this->repo->markPrinter($org, (int) $id, (bool) ($st['ok'] ?? false), isset($st['error']) ? (string) $st['error'] : null);
            }
        }
        $jobs = $this->db->transaction(function () use ($org, $bridge, $ids): array {
            $this->repo->releaseExpired($org, $ids);
            $this->repo->failover($org, $bridge['location_id'], self::FAILOVER_AFTER);

            return $this->repo->claim($org, $ids, $bridge['id'], 5, self::LEASE);
        });
        if (random_int(1, 200) === 1) {
            $this->repo->prune(self::RETENTION_DAYS); // geen cron: af en toe opruimen (F11)
        }
        $byId = array_column($printers, null, 'id');

        return [
            'printers' => array_map(static fn (array $p): array => ['id' => $p['id'], 'name' => $p['name'], 'address' => $p['address'], 'transport' => $p['transport']], $printers),
            'jobs' => array_map(static fn (array $j): array => [
                'id' => (int) $j['id'], 'printer_id' => (int) $j['printer_id'], 'type' => $j['type'], 'attempt' => (int) $j['attempts'],
                'address' => $byId[(int) $j['printer_id']]['address'] ?? null, 'transport' => $byId[(int) $j['printer_id']]['transport'] ?? 'raw',
                'content' => $j['content'],
            ], $jobs),
            'poll_seconds' => 2,
        ];
    }

    /** Resultaat van de bridge voor één job. */
    public function result(array $bridge, int $jobId, bool $ok, ?string $error): string
    {
        $org = $bridge['organization_id'];

        return $this->db->transaction(function () use ($org, $bridge, $jobId, $ok, $error): string {
            $job = $this->repo->job($org, $jobId, true);
            if ($job === null || $job['location_id'] != $bridge['location_id']) {
                throw HttpException::notFound();
            }
            if ($job['status'] === 'printed') {
                return 'printed'; // dubbele bevestiging: niets doen
            }
            if ($job['status'] !== 'claimed' || (int) $job['claimed_by'] !== $bridge['id']) {
                throw HttpException::conflict('not_claimed', 'Deze job is niet (meer) door deze bridge geclaimd.');
            }
            $error = $ok ? null : ($error ?? 'Onbekende fout');
            $this->repo->markPrinter($org, (int) $job['printer_id'], $ok, $error);
            if ($ok) {
                $this->repo->finish($org, $jobId, 'printed', null);

                return 'printed';
            }
            // Opnieuw proberen met oplopende wachttijd (5, 10, 15 … max. 60 s): een korte wifi-storing
            // mag een bon niet meteen laten mislukken. Na MAX_ATTEMPTS: mislukt, met knop Opnieuw (F8).
            $status = (int) $job['attempts'] >= self::MAX_ATTEMPTS ? 'failed' : 'pending';
            $this->repo->finish($org, $jobId, $status, $error, min(60, 5 * (int) $job['attempts']));

            return $status;
        });
    }

    // ---------------------------------------------------------------- intern

    /** @param callable(Layouts, int): string $render */
    private function enqueue(int $org, int $locationId, array $printer, string $type, ?string $sourceType, ?int $sourceId, bool $copy, ?int $userId, callable $render): int
    {
        $location = $this->organizations->findLocation($org, $locationId);
        $layouts = new Layouts(EscPos::columnsFor($printer['paper_width_mm']), $printer['has_cutter'], (string) ($location['timezone'] ?? 'Europe/Brussels'));

        return $this->db->transaction(function () use ($org, $locationId, $printer, $type, $sourceType, $sourceId, $copy, $userId, $render, $layouts): int {
            $id = $this->repo->insertJob($org, $locationId, $printer['id'], $type, $sourceType, $sourceId, $copy, $userId);
            $this->repo->setContent($id, $render($layouts, $id));

            return $id;
        });
    }

    /** Printer voor een afdeling als de modus printer of beide is (bij een herdruk ook bij "scherm"). */
    private function areaPrinter(int $org, int $areaId, bool $evenIfScreen): ?array
    {
        $route = $this->repo->areaRoute($org, $areaId);
        if ($route === null || $route['printer_id'] === null || ($route['mode'] === 'screen' && !$evenIfScreen)) {
            return null;
        }
        $printer = $this->repo->printer($org, $route['printer_id']);

        return $printer !== null && $printer['is_active'] ? $printer : null;
    }

    /** @return array<string, mixed>|null */
    private function sendData(int $org, int $sendId): ?array
    {
        $row = $this->db->query(
            "SELECT s.id, s.production_area_id, s.course, s.sent_at, a.name AS area, o.order_number, o.order_type, t.name AS table_name, o.table_part, o.label,
                    (SELECT COUNT(*) FROM POS_orders p FORCE INDEX (uq_pos_orders_open_table_part) WHERE p.organization_id = o.organization_id AND p.open_table_id = o.table_id) AS parts
               FROM POS_order_sends s JOIN POS_orders o ON o.organization_id = s.organization_id AND o.id = s.order_id
               LEFT JOIN POS_tables t ON t.organization_id = o.organization_id AND t.id = o.table_id
               LEFT JOIN POS_production_areas a ON a.organization_id = s.organization_id AND a.id = s.production_area_id
              WHERE s.organization_id = ? AND s.id = ?",
            [$org, $sendId],
        )->fetch();
        if ($row === false) {
            return null;
        }
        // Sprint 14: "5B" bij een gesplitste tafel, en de naam van de rekening.
        $table = $row['table_name'] !== null && (int) $row['parts'] > 1 ? $row['table_name'] . $row['table_part'] : $row['table_name'];

        return [
            'production_area_id' => $row['production_area_id'] !== null ? (int) $row['production_area_id'] : null,
            'area' => $row['area'], 'order_number' => (int) $row['order_number'], 'order_type' => $row['order_type'], 'table' => $table, 'label' => $row['label'],
            'course' => $row['course'] !== null ? (int) $row['course'] : null, 'sent_at' => $row['sent_at'],
            'lines' => array_map(static fn (array $l): array => [
                'quantity' => $l['quantity'], 'name' => trim($l['product_name'] . ' ' . ($l['variant_name'] ?? '')),
                'modifiers' => array_column($l['modifiers'], 'name'), 'note' => $l['note'], 'voided' => $l['voided_at'] !== null,
            ], $this->orders->linesFor($org, 'l.send_id = ?', [$sendId])),
        ];
    }
}
