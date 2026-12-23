<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Modules\Orders\OfflineContext;
use App\Core\Clock\SystemClock;
use App\Core\Clock\ClockInterface;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Core\Uuid;
use App\Modules\Club\ClubRepository;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Cash\CashService;
use App\Modules\Fiscal\FiscalDevice;
use App\Modules\Fiscal\FiscalJournal;
use App\Modules\Orders\BusinessDay;
use App\Modules\Orders\ManagerApproval;
use App\Modules\Orders\OrderRepository;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Organization\OrganizationSettings;
use App\Modules\Terminals\TerminalService;
use PDOException;

/**
 * Afrekenen op een kassatoestel: pro forma (E2), verkoop met splitsen/samenvoegen (E3/E4),
 * kortingen (E5), betaalwijzen (E6), fooi (E7), cash-afronding (E9) en terugbetaling (E14).
 *
 * Alles gebeurt in één transactie die eerst de journaalkop van de vestiging vergrendelt: tickets
 * van één vestiging worden zo na elkaar uitgegeven (nummering zonder gaten, keten zonder vork).
 * Idempotent op ticket_uuid: een tweede poging na een netwerkfout geeft hetzelfde ticket.
 */
final class CheckoutService
{
    public const METHODS = ['cash', 'card', 'voucher', 'other', 'tokens'];
    private const MAX_LINES = 200;
    private const MAX_CENTS = 10_000_000;

    public function __construct(
        private Database $db,
        private TicketRepository $tickets,
        private OrderRepository $orders,
        private OrganizationRepository $organizations,
        private CashService $cash,
        private FiscalJournal $journal,
        private FiscalDevice $fiscal,
        private ManagerApproval $approval,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private TicketView $view,
        private TerminalService $terminals,
        private OrganizationSettings $settings,
        private ClubRepository $club,
        private \App\Modules\Members\MemberCheckout $memberCheckout,
    ) {
    }

    // ---------------------------------------------------------------- pro forma

    /** @param array<string, mixed> $data @return array<string, mixed> ticket */
    public function proforma(array $device, array $staff, array $data): array
    {
        $this->requirePermission($staff, Permission::PAYMENTS_TAKE, 'af te rekenen');
        $in = new Input($data);
        $uuid = (string) $in->string('ticket_uuid', true, 36);
        $orderUuids = $in->list('order_uuids', true, 20) ?? [];
        $in->validate();
        $this->validUuid($uuid);
        if ($orderUuids === []) {
            throw ValidationException::field('order_uuids', 'Kies minstens één bestelling.');
        }
        if (($replay = $this->replay($device, $uuid, 'proforma')) !== null) {
            return $replay;
        }
        $org = $device['organization_id'];
        $businessDate = $this->openBusinessDate($device);

        return $this->issue($device, $uuid, function (array $position) use ($device, $staff, $org, $orderUuids, $uuid, $businessDate): int {
            $selection = [];
            foreach ($orderUuids as $orderUuid) {
                $order = is_string($orderUuid) && Uuid::isValid($orderUuid) ? $this->orders->findOrderByUuid($org, Uuid::toBinary($orderUuid)) : null;
                if ($order === null || $order['location_id'] !== $device['location_id'] || $order['status'] !== 'open') {
                    throw ValidationException::field('order_uuids', 'Onbekende of afgesloten bestelling.');
                }
                foreach ($this->tickets->unpaidLineIds($org, $order['id']) as $lineId) {
                    $selection[] = ['order_line_id' => $lineId, 'quantity' => null];
                }
            }
            if ($selection === []) {
                throw HttpException::conflict('nothing_to_pay', 'Er staat niets meer open op deze bestelling.');
            }
            $lines = $this->priceSelection($device, $selection);

            return $this->insertTicket($device, $staff, $position, $uuid, 'proforma', $businessDate, $lines, 0, [], null, null, null, null);
        }, 3);
    }

    // ---------------------------------------------------------------- verkoop

    /**
     * @param array<string, mixed> $data ticket_uuid, lines[{order_line_id, quantity, discount?}], discount?, reason?,
     *                                   approver_user_id?, approver_pin?, payments[{method, amount_cents?, tendered_cents?, tip_cents?, reference?}]
     * @return array<string, mixed> ticket
     */
    public function pay(array $device, array $staff, array $data, ?OfflineContext $offline = null): array
    {
        if ($offline === null) {
            $this->requirePermission($staff, Permission::PAYMENTS_TAKE, 'af te rekenen');
        } elseif (!in_array(Permission::PAYMENTS_TAKE, $staff['permissions'], true)) {
            $offline->flag('permission', ['permission' => Permission::PAYMENTS_TAKE, 'user_id' => $staff['id']]);
        }
        $in = new Input($data);
        $uuid = (string) $in->string('ticket_uuid', true, 36);
        $rawLines = $in->list('lines', true, self::MAX_LINES) ?? [];
        $rawPayments = $in->list('payments', false, 10) ?? [];
        $reason = $in->string('reason', false, 120, 3);
        $in->validate();
        $this->validUuid($uuid);
        if ($rawLines === []) {
            throw ValidationException::field('lines', 'Kies minstens één regel.');
        }
        $selection = [];
        $errors = [];
        $seen = [];
        foreach ($rawLines as $i => $raw) {
            $li = new Input(is_array($raw) ? $raw : []);
            $lineId = $li->int('order_line_id', true, 1);
            $qty = $li->int('quantity', true, 1, 999);
            try {
                $li->validate();
                $discount = $this->parseDiscount($raw['discount'] ?? null, "lines.$i.discount");
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors[str_starts_with($f, 'lines.') ? $f : "lines.$i.$f"] = $m;
                }
                continue;
            }
            if (isset($seen[$lineId])) {
                $errors["lines.$i.order_line_id"] = 'Dubbele regel.';
                continue;
            }
            $seen[$lineId] = true;
            $selection[] = ['order_line_id' => (int) $lineId, 'quantity' => (int) $qty, 'discount' => $discount];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $ticketDiscount = $this->parseDiscount($data['discount'] ?? null, 'discount');
        if (($replay = $this->replay($device, $uuid, 'sale')) !== null) {
            return $replay;
        }
        $org = $device['organization_id'];
        $businessDate = $offline?->businessDate ?? $this->openBusinessDate($device);
        $hasDiscount = $ticketDiscount !== null || array_filter($selection, static fn (array $s): bool => $s['discount'] !== null) !== [];
        $approvedBy = null;
        if ($hasDiscount && $offline !== null) {
            throw ValidationException::field('discount', 'Geen korting zonder verbinding.');
        }
        if ($hasDiscount) {
            if ($reason === null) {
                throw ValidationException::field('reason', 'Geef een reden voor de korting.');
            }
            $approvedBy = $this->approval->approve($device, $staff, $data, Permission::ORDERS_DISCOUNT, 'korting geven');
        }

        return $this->issue($device, $uuid, function (array $position) use ($device, $staff, $org, $uuid, $businessDate, $selection, $ticketDiscount, $rawPayments, $reason, $approvedBy, $hasDiscount, $offline): int {
            if ($device['type'] === 'kiosk') {
                // Sprint 25: een kiosk heeft geen kassalade en neemt geen cash aan.
                $session = null;
            } elseif ($offline === null) {
                $session = $this->cash->requireOpen($device, true);
            } else {
                // Sprint 21A: lade intussen gesloten → het ticket staat, het cashgeld in geen enkele lade (markering).
                $session = $this->cash->openFor($device, true);
            }
            $lines = $this->applyDiscounts($this->priceSelection($device, $selection), $ticketDiscount);
            $total = array_sum(array_column($lines, 'total_cents'));
            if ($hasDiscount && array_sum(array_column($lines, 'discount_cents')) === 0) {
                $hasDiscount = false;
            }
            [$payments, $rounding] = $this->settle($total, $rawPayments, $this->tokenInfo($device, $lines));
            // Kaart via de terminal (Sprint 7): alleen een geslaagde, nog vrije terminalbetaling met
            // exact dit bedrag; vergrendeld tot het ticket er is (dezelfde transactie).
            $seenTerminal = [];
            foreach ($payments as $k => $p) {
                if (($p['terminal_uuid'] ?? null) !== null) {
                    if (isset($seenTerminal[$p['terminal_uuid']])) {
                        throw ValidationException::field('payments', 'Dezelfde terminalbetaling staat er twee keer op.');
                    }
                    $seenTerminal[$p['terminal_uuid']] = true;
                    $tp = $this->terminals->lockForTicket($org, $device['location_id'], $p['terminal_uuid'], (int) $p['amount_cents'], (int) $p['tip_cents']);
                    $payments[$k]['terminal_payment_id'] = $tp['id'];
                    $payments[$k]['reference'] ??= $tp['provider_reference'];
                }
            }
            // Sprint 12: lid van het ticket, saldo, lidgeld (zelfde transactie).
            $member = $this->memberCheckout->prepareSale($device, $lines, $payments);
            if ($offline !== null && array_filter($payments, static fn (array $p): bool => !in_array($p['method'], ['cash', 'card'], true) || ($p['terminal_uuid'] ?? null) !== null) !== []) {
                throw ValidationException::field('payments', 'Zonder verbinding alleen cash of kaart (manueel).');
            }
            $cash = $this->cashInDrawer($payments);
            if ($device['type'] === 'kiosk' && array_filter($payments, static fn (array $p): bool => $p['method'] !== 'card' || ($p['terminal_uuid'] ?? null) === null) !== []) {
                throw ValidationException::field('payments', 'Een kiosk rekent alleen af met de betaalterminal.');
            }
            if ($offline !== null && $session === null && $cash !== 0) {
                $offline->flag('no_drawer', ['cash_cents' => $cash]);
            }
            $ticketId = $this->insertTicket($device, $staff, $position, $uuid, 'sale', $businessDate, $lines, $rounding, $payments,
                $hasDiscount ? $reason : null, $hasDiscount ? $approvedBy : null, null, $session['id'] ?? null, $offline);
            $this->memberCheckout->afterSale($device, $staff, $ticketId, $member, $lines, $payments, $businessDate);
            foreach ($payments as $p) {
                if (isset($p['terminal_payment_id'])) {
                    $this->terminals->attach($org, (int) $p['terminal_payment_id'], $ticketId);
                }
            }
            if ($cash !== 0 && $session !== null) {
                $this->cash->recordTicket($org, $session['id'], 'sale', $cash, $ticketId, $staff['id']);
            }
            $this->closePaidOrders($device, $staff, $lines, $ticketId);
            if ($hasDiscount) {
                $this->audit->record($org, 'ticket.discount', $device['location_id'], $staff['id'], $device['id'], 'ticket', $ticketId, [
                    'discount_cents' => array_sum(array_column($lines, 'discount_cents')), 'reason' => $reason, 'approved_by' => $approvedBy,
                ]);
            }

            return $ticketId;
        }, 3); // deadlock bij veel kassa's tegelijk: opnieuw (alleen database; terugbetalen doet dit niet)
    }

    // ---------------------------------------------------------------- terugbetaling

    /**
     * @param array<string, mixed> $data ticket_uuid, lines?[{ticket_line_id, quantity}] (leeg = alles wat nog kan), method, reason, approver_*
     * @return array<string, mixed> creditticket
     */
    public function refund(array $device, array $staff, int $originalId, array $data): array
    {
        $this->requirePermission($staff, Permission::PAYMENTS_TAKE, 'terug te betalen');
        $in = new Input($data);
        $uuid = (string) $in->string('ticket_uuid', true, 36);
        $method = $in->oneOf('method', self::METHODS, true);
        $reason = $in->string('reason', true, 120, 3);
        $rawLines = $in->list('lines', false, self::MAX_LINES) ?? [];
        $in->validate();
        $this->validUuid($uuid);
        if (($replay = $this->replay($device, $uuid, 'refund')) !== null) {
            return $replay;
        }
        $org = $device['organization_id'];
        $original = $this->tickets->find($org, $originalId);
        if ($original === null || $original['location_id'] !== $device['location_id'] || $original['ticket_type'] !== 'sale') {
            throw HttpException::notFound();
        }
        $requested = [];
        foreach ($rawLines as $i => $raw) {
            $li = new Input(is_array($raw) ? $raw : []);
            $id = $li->int('ticket_line_id', true, 1);
            $qty = $li->int('quantity', true, 1, 999);
            $li->validate();
            $requested[(int) $id] = ($requested[(int) $id] ?? 0) + (int) $qty;
        }
        $businessDate = $this->openBusinessDate($device);
        $approvedBy = $this->approval->approve($device, $staff, $data, Permission::PAYMENTS_REFUND, 'terugbetalen');

        $terminalRefund = null;
        if ($method === 'card' && ($data['via_terminal'] ?? false) === true) {
            // Eerst op de kaart terugbetalen via de aanbieder (H8), dan pas het creditticket. Eerst
            // nagaan wat het creditticket nodig heeft, zodat het niet achteraf mislukt.
            $this->cash->requireOpen($device, true);
            $amount = array_sum(array_column($this->refundLines($org, $original, $requested), 'total_cents'));
            $terminalRefund = $this->terminals->refundForTicket($device, $staff, $original['id'], $amount, $uuid);
        }

        return $this->issue($device, $uuid, function (array $position) use ($device, $staff, $org, $uuid, $businessDate, $original, $requested, $method, $reason, $approvedBy, $terminalRefund): int {
            $lines = $this->refundLines($org, $original, $requested);
            $total = array_sum(array_column($lines, 'total_cents'));
            $amount = $method === 'cash' ? TicketMath::roundCash($total) : $total;
            $payments = [['method' => $method, 'amount_cents' => $amount, 'tendered_cents' => null, 'change_cents' => null, 'tip_cents' => 0, 'reference' => null]];
            if ($method === 'tokens') {
                // Sprint 9: vakjes teruggeven kan alleen voor een ticket dat met vakjes betaald werd, en alleen voor regels met vakjes.
                if (!in_array('tokens', array_column($this->tickets->payments($org, $original['id']), 'method'), true)) {
                    throw ValidationException::field('method', 'Dit ticket werd niet met een drankkaart betaald.');
                }
                $info = $this->tokenInfo($device, $lines);
                if ($info['amount'] !== $total) {
                    throw ValidationException::field('method', 'Niet alle regels kunnen in vakjes terugbetaald worden. Kies een andere manier.');
                }
                $payments[0]['tokens'] = $info['tokens'];
            }
            $this->memberCheckout->prepareRefund($org, $original, $payments);
            if ($terminalRefund !== null) {
                if ($terminalRefund['amount_cents'] !== $amount) {
                    throw HttpException::conflict('refund_changed', 'Het terug te betalen bedrag veranderde tijdens het terugbetalen. Bekijk de betaling in Beheer → Toestellen → Betaalterminal.');
                }
                $payments[0]['terminal_payment_id'] = $terminalRefund['id'];
                $payments[0]['reference'] = $terminalRefund['provider_reference'];
            }
            $session = $this->cash->requireOpen($device, true);
            if ($method === 'cash' && $this->cash->expected($org, $session['id']) < $amount) {
                throw HttpException::conflict('drawer_insufficient', 'Er zit niet genoeg geld in de lade voor deze terugbetaling.');
            }
            $ticketId = $this->insertTicket($device, $staff, $position, $uuid, 'refund', $businessDate, $lines, $amount - $total, $payments, $reason, $approvedBy, $original['id'], $session['id']);
            $this->memberCheckout->afterRefund($device, $staff, $original, $ticketId, $lines, $payments);
            if ($method === 'cash') {
                $this->cash->recordTicket($org, $session['id'], 'refund', -$amount, $ticketId, $staff['id']);
            }
            if ($terminalRefund !== null) {
                $this->terminals->attach($org, (int) $terminalRefund['id'], $ticketId);
            }
            $this->audit->record($org, 'ticket.refund', $device['location_id'], $staff['id'], $device['id'], 'ticket', $ticketId, [
                'refund_of' => $original['number'], 'total_cents' => $total, 'method' => $method, 'reason' => $reason, 'approved_by' => $approvedBy,
                'via_terminal' => $terminalRefund !== null,
            ]);

            return $ticketId;
        });
    }

    // ---------------------------------------------------------------- intern

    /**
     * Regels van een terugbetaling (alles wat nog kan, of de gevraagde stuks).
     *
     * @param array<string, mixed> $original
     * @param array<int, int> $requested ticket_line_id => aantal
     * @return list<array<string, mixed>>
     */
    private function refundLines(int $org, array $original, array $requested): array
    {
        $origLines = $this->tickets->lines($org, $original['id']);
        $done = $this->tickets->refunded($org, array_column($origLines, 'id'));
        $byId = array_column($origLines, null, 'id');
        foreach (array_keys($requested) as $id) {
            if (!isset($byId[$id])) {
                throw ValidationException::field('lines', 'Regel hoort niet bij dit ticket.');
            }
        }
        $lines = [];
        foreach ($origLines as $l) {
            $already = $done[$l['id']] ?? ['quantity' => 0, 'gross_cents' => 0, 'total_cents' => 0];
            $left = $l['quantity'] - $already['quantity'];
            $qty = $requested === [] ? $left : ($requested[$l['id']] ?? 0);
            if ($qty === 0) {
                continue;
            }
            if ($qty > $left) {
                throw ValidationException::field('lines', sprintf('Van "%s" kan nog maximaal %d terugbetaald worden.', $l['product_name'], $left));
            }
            // Laatste stuks: exact het restbedrag, zodat de som nooit afwijkt van het origineel.
            $gross = $qty === $left ? $l['gross_cents'] - $already['gross_cents'] : TicketMath::proportional($l['gross_cents'], $qty, $l['quantity']);
            $totalCents = $qty === $left ? $l['total_cents'] - $already['total_cents'] : TicketMath::proportional($l['total_cents'], $qty, $l['quantity']);
            $lines[] = [
                'order_line_id' => $l['order_line_id'], 'refund_of_ticket_line_id' => $l['id'], 'quantity' => $qty,
                'product_name' => $l['product_name'], 'variant_name' => $l['variant_name'], 'modifiers_text' => $l['modifiers_text'],
                'unit_gross_cents' => $l['unit_gross_cents'], 'gross_cents' => $gross, 'discount_cents' => $gross - $totalCents, 'total_cents' => $totalCents,
                'tax_label' => $l['tax_label'], 'tax_rate_basis_points' => $l['tax_rate_basis_points'],
            ];
        }
        if ($lines === []) {
            throw HttpException::conflict('nothing_to_refund', 'Dit ticket is al volledig terugbetaald.');
        }

        return $lines;
    }


    /**
     * Voert de uitgifte uit in één transactie met journaalvergrendeling; vangt een gelijktijdige
     * dubbele poging op (zelfde ticket_uuid) door het bestaande ticket terug te geven.
     *
     * @param callable(array<string, mixed>): int $build
     * @return array<string, mixed>
     */
    private function issue(array $device, string $uuid, callable $build, int $retries = 0): array
    {
        $org = $device['organization_id'];
        try {
            $ticketId = $this->db->transaction(function () use ($org, $device, $uuid, $build): int {
                $position = $this->journal->reserve($org, $device['location_id']);
                $existing = $this->tickets->findByUuid(Uuid::toBinary($uuid));
                if ($existing !== null) {
                    return -1; // intussen door een andere poging uitgegeven
                }

                return $build($position);
            }, $retries);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000' || $this->tickets->findByUuid(Uuid::toBinary($uuid)) === null) {
                throw $e;
            }
            $ticketId = -1;
        }
        if ($ticketId === -1) {
            $existing = $this->tickets->findByUuid(Uuid::toBinary($uuid));
            if ($existing === null || $existing['organization_id'] !== $org || $existing['location_id'] !== $device['location_id']) {
                throw HttpException::conflict('ticket_reused', 'Dit ticketnummer hoort bij een andere vestiging.');
            }

            return $this->view->build($org, $existing['id']) + ['replayed' => true];
        }

        return $this->view->build($org, $ticketId) + ['replayed' => false];
    }

    /** @return array<string, mixed>|null bestaand ticket bij een herhaalde poging */
    private function replay(array $device, string $uuid, string $type): ?array
    {
        $existing = $this->tickets->findByUuid(Uuid::toBinary($uuid));
        if ($existing === null) {
            return null;
        }
        if ($existing['organization_id'] !== $device['organization_id'] || $existing['location_id'] !== $device['location_id'] || $existing['ticket_type'] !== $type) {
            throw HttpException::conflict('ticket_reused', 'Deze ticketsleutel is al voor iets anders gebruikt.');
        }

        return $this->view->build($device['organization_id'], $existing['id']) + ['replayed' => true];
    }

    /**
     * Controleert de gekozen bestelregels en maakt de momentopname. quantity null = alles wat openstaat.
     *
     * @param list<array{order_line_id: int, quantity: ?int, discount?: ?array}> $selection
     * @return list<array<string, mixed>>
     */
    private function priceSelection(array $device, array $selection): array
    {
        $org = $device['organization_id'];
        $ids = array_column($selection, 'order_line_id');
        $rows = $this->tickets->orderLinesForCheckout($org, $ids);
        $paid = $this->orders->paidQuantities($org, $ids);
        $lines = [];
        foreach ($selection as $i => $s) {
            $r = $rows[$s['order_line_id']] ?? null;
            if ($r === null || (int) $r['location_id'] !== $device['location_id']) {
                throw ValidationException::field("lines.$i.order_line_id", 'Onbekende regel.');
            }
            if ($r['order_status'] !== 'open') {
                throw HttpException::conflict('order_closed', sprintf('Bestelling #%d is al afgesloten.', $r['order_number']));
            }
            if ($r['voided_at'] !== null) {
                throw ValidationException::field("lines.$i.order_line_id", sprintf('"%s" is geannuleerd.', $r['product_name']));
            }
            $left = (int) $r['quantity'] - ($paid[$s['order_line_id']] ?? 0);
            $qty = $s['quantity'] ?? $left;
            if ($qty < 1 || $qty > $left) {
                throw HttpException::conflict('already_paid', sprintf('Van "%s" staat nog %d open (iemand anders rekende intussen af?).', $r['product_name'], $left));
            }
            $unit = (int) $r['unit_price_cents'] + (int) $r['modifiers_price_cents'];
            $gross = $unit * $qty;
            $lines[] = [
                'order_line_id' => $s['order_line_id'], 'order_id' => (int) $r['order_id'], 'quantity' => $qty,
                'product_name' => $r['product_name'], 'variant_name' => $r['variant_name'], 'modifiers_text' => $r['modifiers_text'],
                'unit_gross_cents' => $unit, 'gross_cents' => $gross, 'discount_cents' => 0, 'total_cents' => $gross,
                'tax_label' => $r['tax_label'], 'tax_rate_basis_points' => (int) $r['tax_rate_basis_points'],
                'line_discount' => $s['discount'] ?? null,
                'token_count' => $r['token_count'] !== null ? (int) $r['token_count'] : null, 'is_prepaid' => (bool) $r['is_prepaid'],
            ];
        }

        return $lines;
    }

    /**
     * Sprint 9 (B1): wat de drankkaart op deze regels kan betalen. Alleen regels met vakjes (geen
     * verkoop van een drankkaart); bedrag = het eurobedrag van die regels (na korting).
     *
     * @param list<array<string, mixed>> $lines
     * @return array{amount: int, tokens: int, enabled: bool}
     */
    private function tokenInfo(array $device, array $lines): array
    {
        $enabled = $this->club->tokenValue($device['organization_id'], $device['location_id']) !== null;
        $tokenCounts = $this->tickets->tokenCounts($device['organization_id'], array_column($lines, 'order_line_id'));
        $amount = 0;
        $tokens = 0;
        foreach ($lines as $l) {
            $t = $tokenCounts[$l['order_line_id']] ?? null;
            if ($enabled && $t !== null) {
                $amount += $l['total_cents'];
                $tokens += $t * $l['quantity'];
            }
        }

        return ['amount' => $amount, 'tokens' => $tokens, 'enabled' => $enabled];
    }

    /**
     * Regelkorting per regel, daarna de ticketkorting naar rato over het restbedrag (grootste rest).
     *
     * @param list<array<string, mixed>> $lines
     * @param array{type: string, value: int}|null $ticketDiscount
     * @return list<array<string, mixed>>
     */
    private function applyDiscounts(array $lines, ?array $ticketDiscount): array
    {
        foreach ($lines as $i => $l) {
            $lines[$i]['discount_cents'] = TicketMath::discountOn($l['gross_cents'], $l['line_discount']);
            $lines[$i]['total_cents'] = $l['gross_cents'] - $lines[$i]['discount_cents'];
        }
        if ($ticketDiscount !== null) {
            $remaining = array_column($lines, 'total_cents');
            $shares = TicketMath::distribute(TicketMath::discountOn(array_sum($remaining), $ticketDiscount), $remaining);
            foreach ($lines as $i => $l) {
                $lines[$i]['discount_cents'] += $shares[$i];
                $lines[$i]['total_cents'] -= $shares[$i];
            }
        }

        return $lines;
    }

    /**
     * Betalingen controleren. Niet-cash dekt een deel; cash dekt de rest, afgerond op 5 cent (E9).
     *
     * @param list<mixed> $raw
     * @return array{0: list<array<string, mixed>>, 1: int} betalingen en afronding
     */
    private function settle(int $total, array $raw, array $tokenInfo = ['amount' => 0, 'tokens' => 0]): array
    {
        $tokensSeen = false;
        $payments = [];
        $errors = [];
        $cashIndex = null;
        foreach ($raw as $i => $p) {
            $in = new Input(is_array($p) ? $p : []);
            $method = $in->oneOf('method', self::METHODS, true);
            $amount = $in->int('amount_cents', $method !== 'cash' && $method !== 'tokens', 0, self::MAX_CENTS);
            $tendered = $in->int('tendered_cents', false, 0, self::MAX_CENTS);
            $tip = $in->int('tip_cents', false, 0, self::MAX_CENTS) ?? 0;
            $reference = $in->string('reference', false, 40);
            $terminalUuid = $in->string('terminal_payment_uuid', false, 36);
            try {
                $in->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors["payments.$i.$f"] = $m;
                }
                continue;
            }
            if ($method === 'cash') {
                if ($cashIndex !== null) {
                    $errors["payments.$i.method"] = 'Maximaal één cashbetaling per ticket.';
                    continue;
                }
                $cashIndex = $i;
            } elseif ($tendered !== null) {
                $errors["payments.$i.tendered_cents"] = 'Alleen bij cash.';
                continue;
            } elseif ($method === 'tokens' && $amount === null) {
                $amount = $tokenInfo['amount'];
            } elseif ((int) $amount === 0) {
                $errors["payments.$i.amount_cents"] = 'Bedrag moet groter dan 0 zijn.';
                continue;
            }
            if ($terminalUuid !== null && $method !== 'card') {
                $errors["payments.$i.terminal_payment_uuid"] = 'Alleen bij een kaartbetaling.';
                continue;
            }
            $tokens = null;
            if ($method === 'tokens') {
                // Sprint 9 (B1): de drankkaart dekt precies de regels met vakjes; de kassa rekent het bedrag niet zelf uit.
                if ($tokensSeen) {
                    $errors["payments.$i.method"] = 'Maximaal één drankkaartbetaling per ticket.';
                    continue;
                }
                $tokensSeen = true;
                if ($tokenInfo['amount'] === 0) {
                    $errors["payments.$i.method"] = $tokenInfo['enabled'] ?? true
                        ? 'Niets op dit ticket kan met een drankkaart betaald worden.'
                        : 'De drankkaart wordt in deze vestiging niet gebruikt (Beheer → Start).';
                    continue;
                }
                if ($tip !== 0) {
                    $errors["payments.$i.tip_cents"] = 'Geen fooi op een drankkaart.';
                    continue;
                }
                if ($amount !== $tokenInfo['amount']) {
                    $errors["payments.$i.amount_cents"] = sprintf('Met de drankkaart: %d vakjes (%s).', $tokenInfo['tokens'], self::euro($tokenInfo['amount']));
                    continue;
                }
                $tokens = $tokenInfo['tokens'];
            }
            $payments[$i] = ['method' => $method, 'amount_cents' => $amount, 'tendered_cents' => $tendered, 'change_cents' => null, 'tip_cents' => $tip, 'reference' => $reference, 'terminal_uuid' => $terminalUuid, 'tokens' => $tokens,
                // Sprint 12 (Q6): vakjes van het saldo van het lid in plaats van de papieren kaart.
                'from_balance' => $method === 'tokens' && is_array($p) && ($p['from_balance'] ?? false) === true];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $nonCash = 0;
        foreach ($payments as $i => $p) {
            if ($i !== $cashIndex) {
                $nonCash += $p['amount_cents'];
            }
        }
        $rounding = 0;
        if ($cashIndex !== null) {
            $due = $total - $nonCash;
            if ($due <= 0) {
                throw ValidationException::field('payments', 'De andere betalingen dekken al het hele bedrag; cash is niet meer nodig.');
            }
            $amount = TicketMath::roundCash($due);
            $rounding = $amount - $due;
            $cash = &$payments[$cashIndex];
            if ($cash['amount_cents'] !== null && $cash['amount_cents'] !== $amount) {
                throw ValidationException::field("payments.$cashIndex.amount_cents", sprintf('Cash te betalen: %s (afgerond op 5 cent).', self::euro($amount)));
            }
            $cash['amount_cents'] = $amount;
            $cash['tendered_cents'] ??= $amount + $cash['tip_cents'];
            if ($cash['tendered_cents'] < $amount + $cash['tip_cents']) {
                throw ValidationException::field("payments.$cashIndex.tendered_cents", 'Gegeven bedrag is te laag.');
            }
            $cash['change_cents'] = $cash['tendered_cents'] - $amount - $cash['tip_cents'];
            unset($cash);
        } elseif ($nonCash !== $total) {
            throw ValidationException::field('payments', $nonCash < $total
                ? sprintf('Nog te betalen: %s.', self::euro($total - $nonCash))
                : sprintf('Er is %s te veel betaald (fooi apart ingeven).', self::euro($nonCash - $total)));
        }

        return [array_values($payments), $rounding];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param list<array<string, mixed>> $payments
     */
    private function insertTicket(array $device, array $staff, array $position, string $uuid, string $type, string $businessDate, array $lines, int $rounding,
        array $payments, ?string $reason, ?int $approvedBy, ?int $refundOf, ?int $sessionId, ?OfflineContext $offline = null): int
    {
        $org = $device['organization_id'];
        $gross = array_sum(array_column($lines, 'gross_cents'));
        $discount = array_sum(array_column($lines, 'discount_cents'));
        $ticketId = $this->tickets->insertTicket([
            'uuid' => Uuid::toBinary($uuid), 'organization_id' => $org, 'location_id' => $device['location_id'], 'business_date' => $businessDate,
            'ticket_type' => $type, 'number' => $this->tickets->nextNumber($device['location_id'], $type), 'refund_of_ticket_id' => $refundOf,
            'gross_cents' => $gross, 'discount_cents' => $discount, 'total_cents' => $gross - $discount, 'rounding_cents' => $rounding,
            'tip_cents' => array_sum(array_column($payments, 'tip_cents')), 'reason' => $reason, 'approved_by_user_id' => $approvedBy,
            'cash_session_id' => $sessionId, 'issued_by_user_id' => $staff['id'], 'issued_by_device_id' => $device['id'],
            'journal_seq' => $position['seq'], 'fiscal_mode' => $this->fiscal->mode(),
            'vat_regime' => $this->settings->get($org)['vat_regime'],
            // Sprint 9: evenement (bij een terugbetaling dat van het oorspronkelijke ticket).
            'event_id' => $refundOf !== null ? ($this->tickets->find($org, $refundOf)['event_id'] ?? null) : ($this->club->activeEvent($org, $device['location_id'])['id'] ?? null),
            // Sprint 21A: zonder internet verkocht: voorlopig nummer, echt tijdstip, markeringen.
            'offline_ref' => $offline?->offlineRef,
            'sold_at' => $offline !== null ? SystemClock::toDb($offline->occurredAt) : null,
            'offline_flags' => $offline !== null && $offline->kinds() !== [] ? implode(',', $offline->kinds()) : null,
        ]);
        foreach ($lines as $l) {
            $this->tickets->insertLine($org, $ticketId, $l);
        }
        foreach (TicketMath::vatBreakdown($lines) as $v) {
            $this->tickets->insertVat($org, $ticketId, $v);
        }
        foreach ($payments as $p) {
            $this->tickets->insertPayment($org, $ticketId, $p);
        }
        $payload = (array) $this->tickets->journalPayload($org, $ticketId);
        $this->fiscal->register($payload); // modus "none": niets; later: FDM-handtekening opslaan
        $this->journal->append($position, 'ticket.' . $type, $ticketId, $payload);

        return $ticketId;
    }

    /** @param list<array<string, mixed>> $lines */
    private function closePaidOrders(array $device, array $staff, array $lines, int $ticketId): void
    {
        $org = $device['organization_id'];
        foreach (array_unique(array_column($lines, 'order_id')) as $orderId) {
            $closed = $this->tickets->unpaidLineIds($org, $orderId) === [];
            if ($closed) {
                $this->orders->setOrderStatus($org, $orderId, 'closed');
            }
            $this->orders->event($org, $device['location_id'], $closed ? 'order.closed' : 'order.paid', $orderId, null, null, $staff['id'], $device['id'], ['ticket_id' => $ticketId]);
        }
    }

    /** Wat er werkelijk in de lade komt: cashbedrag + cashfooi. @param list<array<string, mixed>> $payments */
    private function cashInDrawer(array $payments): int
    {
        $sum = 0;
        foreach ($payments as $p) {
            if ($p['method'] === 'cash') {
                $sum += $p['amount_cents'] + $p['tip_cents'];
            }
        }

        return $sum;
    }

    /** Bedrijfsdag van nu; 409 als die al met een Z-rapport is afgesloten. */
    private function openBusinessDate(array $device): string
    {
        $location = $this->organizations->findLocation($device['organization_id'], $device['location_id']);
        if ($location === null) {
            throw HttpException::notFound();
        }
        $date = BusinessDay::for($this->clock->now(), (string) $location['timezone'], (string) $location['business_day_starts_at']);
        if ($this->tickets->zExists($device['location_id'], $date)) {
            throw HttpException::conflict('day_closed', 'Deze bedrijfsdag is al afgesloten met een Z-rapport. Afrekenen kan weer vanaf de volgende bedrijfsdag.');
        }

        return $date;
    }

    /** @return array{type: string, value: int}|null */
    private function parseDiscount(mixed $raw, string $field): ?array
    {
        if ($raw === null) {
            return null;
        }
        $in = new Input(is_array($raw) ? $raw : []);
        $type = $in->oneOf('type', ['percent', 'amount'], true);
        $value = $in->int('value', true, 1, $type === 'percent' ? 100 : self::MAX_CENTS);
        try {
            $in->validate();
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors() as $f => $m) {
                $errors["$field.$f"] = $m;
            }
            throw new ValidationException($errors);
        }

        return ['type' => (string) $type, 'value' => (int) $value];
    }

    private function validUuid(string $uuid): void
    {
        if (!Uuid::isValid($uuid)) {
            throw ValidationException::field('ticket_uuid', 'Ongeldige UUID.');
        }
    }

    private function requirePermission(array $staff, string $permission, string $what): void
    {
        if (!in_array($permission, $staff['permissions'], true)) {
            throw HttpException::forbidden("Je hebt geen recht om $what op dit toestel.");
        }
    }

    private static function euro(int $cents): string
    {
        return '€ ' . number_format($cents / 100, 2, ',', '.');
    }
}
