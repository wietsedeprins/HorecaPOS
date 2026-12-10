<?php

declare(strict_types=1);

namespace App\Modules\Cash;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Club\ClubRepository;
use App\Modules\Club\ClubService;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Fiscal\FiscalJournal;
use PDOException;

/**
 * Kassalade per toestel (E8): openen met wisselgeld, storten/opnemen met reden, openen zonder
 * verkoop, sluiten met telling (verwacht vs. geteld). Elke stap staat in het financieel journaal.
 */
final class CashService
{
    public const MAX_CENTS = 10_000_000; // € 100.000

    public function __construct(
        private Database $db,
        private CashRepository $cash,
        private FiscalJournal $journal,
        private AuditLogger $audit,
        private ClubService $club,
        private ClubRepository $clubRepo,
    ) {
    }

    /** @return array<string, mixed>|null open lade met verwacht saldo */
    public function current(array $device): ?array
    {
        $session = $this->cash->openForDevice($device['organization_id'], $device['id']);

        return $session === null ? null : $this->view($device['organization_id'], $session);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function open(array $device, array $staff, array $data): array
    {
        $this->requireDrawer($staff);
        $in = new Input($data);
        $float = $in->int('opening_float_cents', true, 0, self::MAX_CENTS);
        $in->validate();
        $org = $device['organization_id'];
        try {
            $id = $this->db->transaction(function () use ($org, $device, $staff, $float): int {
                $position = $this->journal->reserve($org, $device['location_id']);
                $id = $this->cash->insertSession($org, $device['location_id'], $device['id'], (int) $float, $staff['id']);
                $this->cash->insertMovement($org, $id, 'opening_float', (int) $float, null, null, $staff['id']);
                $this->journal->append($position, 'drawer.opened', $id, [
                    'session_id' => $id, 'device_id' => $device['id'], 'user_id' => $staff['id'], 'opening_float_cents' => (int) $float,
                ]);

                return $id;
            });
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw HttpException::conflict('drawer_open', 'Op dit toestel is al een kassalade open.');
            }
            throw $e;
        }

        return $this->view($org, (array) $this->cash->find($org, $id));
    }

    /** Storting, opname of lade openen zonder verkoop. @param array<string, mixed> $data @return array<string, mixed> */
    public function movement(array $device, array $staff, array $data): array
    {
        $this->requireDrawer($staff);
        $in = new Input($data);
        $type = $in->oneOf('type', ['paid_in', 'paid_out', 'no_sale'], true);
        $amount = $in->int('amount_cents', $type !== 'no_sale', 0, self::MAX_CENTS) ?? 0;
        $reason = $in->string('reason', true, 120, 3);
        $categoryId = $in->int('category_id', false, 1);
        $in->validate();
        if ($type !== 'no_sale' && $amount <= 0) {
            throw ValidationException::field('amount_cents', 'Bedrag moet groter dan 0 zijn.');
        }
        $org = $device['organization_id'];
        // Sprint 9 (B5): categorie voor het kasboek; een uitgave tijdens een actief evenement telt als kost van dat evenement.
        $categoryId = $this->club->categoryFor($org, $categoryId, (string) $type);
        $eventId = $type === 'no_sale' ? null : ($this->clubRepo->activeEvent($org, $device['location_id'])['id'] ?? null);
        $signed = match ($type) { 'paid_in' => $amount, 'paid_out' => -$amount, default => 0 };

        return $this->db->transaction(function () use ($org, $device, $staff, $type, $signed, $reason, $categoryId, $eventId): array {
            $position = $this->journal->reserve($org, $device['location_id']);
            $session = $this->requireOpen($device, true);
            if ($signed < 0 && $this->expected($org, $session['id']) + $signed < 0) {
                throw HttpException::conflict('drawer_insufficient', 'Er zit niet genoeg geld in de lade voor deze opname.');
            }
            $movementId = $this->cash->insertMovement($org, $session['id'], (string) $type, $signed, null, $reason, $staff['id'], $categoryId, $eventId);
            $this->journal->append($position, 'drawer.movement', $movementId, [
                'session_id' => $session['id'], 'type' => $type, 'amount_cents' => $signed, 'reason' => $reason, 'user_id' => $staff['id'],
            ]);
            $this->audit->record($org, 'cash.' . $type, $device['location_id'], $staff['id'], $device['id'], 'cash_session', $session['id'], ['amount_cents' => $signed, 'reason' => $reason]);

            return $this->view($org, $session);
        });
    }

    /** @param array<string, mixed> $data @return array<string, mixed> afgesloten lade */
    public function close(array $device, array $staff, array $data): array
    {
        $this->requireDrawer($staff);
        $in = new Input($data);
        $counted = $in->int('counted_cents', true, 0, self::MAX_CENTS);
        $note = $in->string('note', false, 200);
        $counts = is_array($data['counts'] ?? null) ? $data['counts'] : null;
        $in->validate();
        $countsJson = null;
        if ($counts !== null) {
            $clean = [];
            foreach ($counts as $denomination => $n) {
                if (!preg_match('/^\d{1,5}$/', (string) $denomination) || !is_int($n) || $n < 0 || $n > 100000) {
                    throw ValidationException::field('counts', 'Ongeldige telling.');
                }
                $clean[(string) $denomination] = $n;
            }
            $countsJson = json_encode($clean, JSON_THROW_ON_ERROR);
        }
        $org = $device['organization_id'];

        return $this->db->transaction(function () use ($org, $device, $staff, $counted, $note, $countsJson): array {
            $position = $this->journal->reserve($org, $device['location_id']);
            $session = $this->requireOpen($device, true);
            $expected = $this->expected($org, $session['id']);
            $this->cash->close($org, $session['id'], $staff['id'], $expected, (int) $counted, $countsJson, $note);
            $this->journal->append($position, 'drawer.closed', $session['id'], [
                'session_id' => $session['id'], 'user_id' => $staff['id'], 'expected_cents' => $expected, 'counted_cents' => (int) $counted,
                'difference_cents' => (int) $counted - $expected, 'totals' => $this->cash->totals($org, $session['id']),
            ]);
            $this->audit->record($org, 'cash.closed', $device['location_id'], $staff['id'], $device['id'], 'cash_session', $session['id'], [
                'expected_cents' => $expected, 'counted_cents' => (int) $counted, 'difference_cents' => (int) $counted - $expected,
            ]);

            return $this->view($org, (array) $this->cash->find($org, $session['id']));
        });
    }

    /** Open lade van dit toestel (voor afrekenen); 409 als er geen is. @return array<string, mixed> */
    /** Sprint 21A: open lade van dit toestel, of null (offline afrekening na het sluiten). @return array<string, mixed>|null */
    public function openFor(array $device, bool $forUpdate = false): ?array
    {
        return $this->cash->openForDevice($device['organization_id'], $device['id'], $forUpdate);
    }

    public function requireOpen(array $device, bool $forUpdate = false): array
    {
        $session = $this->cash->openForDevice($device['organization_id'], $device['id'], $forUpdate);
        if ($session === null) {
            throw HttpException::conflict('drawer_closed', 'Open eerst de kassalade op dit toestel (Lade → Openen).');
        }

        return $session;
    }

    public function recordTicket(int $org, int $sessionId, string $type, int $amountCents, int $ticketId, int $userId): void
    {
        $this->cash->insertMovement($org, $sessionId, $type, $amountCents, $ticketId, null, $userId);
    }

    public function expected(int $org, int $sessionId): int
    {
        return array_sum($this->cash->totals($org, $sessionId));
    }

    /** @param array<string, mixed> $session @return array<string, mixed> */
    private function view(int $org, array $session): array
    {
        $totals = $this->cash->totals($org, $session['id']);

        return [
            'id' => $session['id'], 'status' => $session['status'], 'opened_at' => $session['opened_at'], 'closed_at' => $session['closed_at'],
            'opening_float_cents' => $session['opening_float_cents'], 'totals' => $totals, 'expected_cents' => array_sum($totals),
            'counted_cents' => $session['counted_cents'], 'difference_cents' => $session['difference_cents'],
        ];
    }

    private function requireDrawer(array $staff): void
    {
        if (!in_array(Permission::CASH_DRAWER, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht om de kassalade te beheren.');
        }
    }
}
