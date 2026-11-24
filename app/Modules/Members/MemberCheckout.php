<?php

declare(strict_types=1);

namespace App\Modules\Members;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\ValidationException;
use App\Modules\Audit\AuditLogger;
use App\Modules\Club\ClubRepository;

/**
 * Leden bij het afrekenen (Sprint 12), aangeroepen door de CheckoutService binnen dezelfde
 * transactie als het ticket: lukt iets niet (bv. te weinig saldo), dan bestaat het ticket niet.
 *
 *  - Het lid van het ticket = het lid van de bestelling(en) van de gekozen regels.
 *  - Drankkaart van het saldo (Q6): vakjes eraf, nooit onder nul.
 *  - Een drankkaart verkopen aan een lid, met de digitale drankkaart aan: vakjes op het saldo
 *    (aantal = bedrag / waarde van een vakje).
 *  - Lidgeld (Q5): "lid tot" wordt het einde van het seizoen; bij terugbetalen teruggedraaid.
 */
final class MemberCheckout
{
    public function __construct(
        private Database $db,
        private MemberService $members,
        private ClubRepository $club,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Vóór het ticket: lid bepalen en alles nagaan. Zet member_id op betalingen van het saldo.
     *
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $payments (by reference)
     * @return array<string, mixed>|null het lid
     */
    public function prepareSale(array $device, array $lines, array &$payments): ?array
    {
        $org = $device['organization_id'];
        $member = $this->ticketMember($org, $lines);
        $fromBalance = array_filter($payments, static fn (array $p): bool => ($p['from_balance'] ?? false) === true);
        if ($fromBalance !== []) {
            if (!$this->members->settings($org)['digital_tokens']) {
                throw ValidationException::field('payments', 'De digitale drankkaart staat uit (Beheer → Vereniging → Leden).');
            }
            if ($member === null) {
                throw ValidationException::field('payments', 'Kies eerst het lid (knop Lid) om met het saldo te betalen.');
            }
            foreach ($payments as $k => $p) {
                if (($p['from_balance'] ?? false) === true) {
                    $payments[$k]['member_id'] = (int) $member['id'];
                }
            }
        }
        $fees = $this->membershipLines($org, $lines);
        if ($fees !== []) {
            if (!$this->members->settings($org)['enabled']) {
                throw ValidationException::field('lines', 'Ledenbeheer staat uit: lidgeld kan niet afgerekend worden.');
            }
            if ($member === null) {
                throw ValidationException::field('lines', 'Kies het lid voor het lidgeld (knop Lid), of maak eerst een nieuw lid aan.');
            }
            if (array_sum(array_column($fees, 'quantity')) !== 1) {
                throw ValidationException::field('lines', 'Lidgeld: één keer per ticket en per lid.');
            }
        }

        return $member;
    }

    /** Na het ticket (zelfde transactie). @param list<array<string, mixed>> $lines @param list<array<string, mixed>> $payments */
    public function afterSale(array $device, array $staff, int $ticketId, ?array $member, array $lines, array $payments, string $businessDate): void
    {
        if ($member === null) {
            return;
        }
        $org = $device['organization_id'];
        $memberId = (int) $member['id'];
        $this->db->query('UPDATE POS_tickets SET member_id = ? WHERE organization_id = ? AND id = ?', [$memberId, $org, $ticketId]);
        foreach ($payments as $p) {
            if (($p['member_id'] ?? null) !== null) {
                $this->members->moveTokens($org, $memberId, 'payment', -(int) $p['tokens'], $ticketId, $staff['id'], $device['id']);
            }
        }
        $topup = $this->topupTokens($device, $lines);
        if ($topup > 0) {
            $this->members->moveTokens($org, $memberId, 'topup', $topup, $ticketId, $staff['id'], $device['id']);
        }
        foreach ($this->membershipLines($org, $lines) as $fee) {
            $current = $this->members->find($org, $memberId);
            $until = $this->members->feeValidUntil($org, $businessDate, $current['status'] === 'active' ? $current['valid_until'] : null);
            $this->db->query("UPDATE POS_members SET valid_until = ?, status = 'active', left_at = NULL WHERE organization_id = ? AND id = ?", [$until, $org, $memberId]);
            $this->db->query('INSERT INTO POS_member_fees (organization_id, member_id, ticket_id, amount_cents, season_end, valid_until_before, valid_until_after, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$org, $memberId, $ticketId, (int) $fee['total_cents'], $until, $current['valid_until'], $until, SystemClock::toDb($this->clock->now())]);
            $this->audit->record($org, 'member.fee_paid', $device['location_id'], $staff['id'], $device['id'], 'member', $memberId, ['ticket_id' => $ticketId, 'valid_until' => $until]);
        }
    }

    /**
     * Terugbetaling: vakjes terug op het saldo als het origineel van het saldo betaald werd; een
     * terugbetaalde drankkaart gaat van het saldo af; lidgeld wordt teruggedraaid.
     *
     * @param list<array<string, mixed>> $payments (by reference)
     */
    public function prepareRefund(int $org, array $original, array &$payments): void
    {
        if (($payments[0]['method'] ?? null) !== 'tokens') {
            return;
        }
        $member = $this->db->query("SELECT member_id FROM POS_ticket_payments WHERE organization_id = ? AND ticket_id = ? AND method = 'tokens' AND member_id IS NOT NULL LIMIT 1", [$org, $original['id']])->fetchColumn();
        if ($member !== false) {
            $payments[0]['member_id'] = (int) $member;
        }
    }

    /** @param list<array<string, mixed>> $lines refundregels @param list<array<string, mixed>> $payments */
    public function afterRefund(array $device, array $staff, array $original, int $creditId, array $lines, array $payments): void
    {
        $org = $device['organization_id'];
        $memberId = $this->db->query('SELECT member_id FROM POS_tickets WHERE organization_id = ? AND id = ?', [$org, $original['id']])->fetchColumn();
        if ($memberId === false || $memberId === null) {
            return;
        }
        $memberId = (int) $memberId;
        $this->db->query('UPDATE POS_tickets SET member_id = ? WHERE organization_id = ? AND id = ?', [$memberId, $org, $creditId]);
        foreach ($payments as $p) {
            if (($p['member_id'] ?? null) !== null) {
                $this->members->moveTokens($org, $memberId, 'refund', (int) $p['tokens'], $creditId, $staff['id'], $device['id']);
            }
        }
        // Een drankkaart die op het saldo kwam: die vakjes gaan er weer af (alleen als ze er nog zijn).
        $toppedUp = (int) $this->db->query("SELECT COALESCE(SUM(tokens), 0) FROM POS_member_token_movements WHERE organization_id = ? AND ticket_id = ? AND kind = 'topup'", [$org, $original['id']])->fetchColumn();
        if ($toppedUp > 0) {
            $remove = min($toppedUp, $this->topupTokens($device, $lines));
            if ($remove > 0) {
                $this->members->moveTokens($org, $memberId, 'refund', -$remove, $creditId, $staff['id'], $device['id'], 'Drankkaart terugbetaald');
            }
        }
        if ($this->membershipLines($org, $lines) !== []) {
            $fee = $this->db->query('SELECT * FROM POS_member_fees WHERE organization_id = ? AND ticket_id = ? AND refunded_at IS NULL', [$org, $original['id']])->fetch();
            if ($fee !== false) {
                $this->db->query('UPDATE POS_member_fees SET refunded_at = ? WHERE id = ?', [SystemClock::toDb($this->clock->now()), $fee['id']]);
                // Alleen terugdraaien als er intussen geen nieuwer lidgeld betaald werd.
                $this->db->query('UPDATE POS_members SET valid_until = ? WHERE organization_id = ? AND id = ? AND valid_until = ?',
                    [$fee['valid_until_before'], $org, $memberId, $fee['valid_until_after']]);
                $this->audit->record($org, 'member.fee_refunded', $device['location_id'], $staff['id'], $device['id'], 'member', $memberId, ['ticket_id' => $original['id']]);
            }
        }
    }

    /** Het lid van de bestelling(en) van deze regels; twee verschillende leden op één ticket kan niet. */
    private function ticketMember(int $org, array $lines): ?array
    {
        $orderIds = array_values(array_unique(array_map('intval', array_column($lines, 'order_id'))));
        if ($orderIds === [] || !$this->members->settings($org)['enabled']) {
            return null;
        }
        $ids = $this->db->query('SELECT DISTINCT member_id FROM POS_orders WHERE organization_id = ? AND member_id IS NOT NULL AND id IN (' . implode(',', array_fill(0, count($orderIds), '?')) . ')',
            array_merge([$org], $orderIds))->fetchAll(\PDO::FETCH_COLUMN);
        if (count($ids) > 1) {
            throw HttpException::conflict('several_members', 'Deze regels horen bij verschillende leden. Reken ze apart af.');
        }
        if ($ids === []) {
            return null;
        }
        $m = $this->members->find($org, (int) $ids[0]);
        if ($m === null || $m['status'] === 'anonymized') {
            return null;
        }

        return $m;
    }

    /** Vakjes voor de verkochte drankkaarten (digitale drankkaart aan). */
    private function topupTokens(array $device, array $lines): int
    {
        $org = $device['organization_id'];
        if (!$this->members->settings($org)['digital_tokens']) {
            return 0;
        }
        $value = $this->club->tokenValue($org, $device['location_id']);
        if ($value === null) {
            return 0;
        }
        $prepaid = $this->flags($org, $lines)['prepaid'];
        $tokens = 0;
        foreach ($lines as $l) {
            if (isset($prepaid[(int) $l['order_line_id']])) {
                $tokens += intdiv((int) $l['total_cents'], $value);
            }
        }

        return $tokens;
    }

    /** @return list<array<string, mixed>> regels met lidgeld */
    private function membershipLines(int $org, array $lines): array
    {
        $fees = $this->flags($org, $lines)['membership'];

        return array_values(array_filter($lines, static fn (array $l): bool => isset($fees[(int) $l['order_line_id']])));
    }

    /** @return array{prepaid: array<int, true>, membership: array<int, true>} */
    private function flags(int $org, array $lines): array
    {
        $ids = array_values(array_unique(array_map('intval', array_column($lines, 'order_line_id'))));
        $out = ['prepaid' => [], 'membership' => []];
        if ($ids === []) {
            return $out;
        }
        foreach ($this->db->query('SELECT ol.id, ol.is_prepaid, p.is_membership FROM POS_order_lines ol
                JOIN POS_product_variants v ON v.organization_id = ol.organization_id AND v.id = ol.variant_id
                JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
                WHERE ol.organization_id = ? AND ol.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', array_merge([$org], $ids))->fetchAll() as $r) {
            if ((int) $r['is_prepaid'] === 1) {
                $out['prepaid'][(int) $r['id']] = true;
            }
            if ((int) $r['is_membership'] === 1) {
                $out['membership'][(int) $r['id']] = true;
            }
        }

        return $out;
    }
}
