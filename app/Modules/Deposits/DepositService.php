<?php

declare(strict_types=1);

namespace App\Modules\Deposits;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Core\Uuid;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Cash\CashRepository;
use App\Modules\Cash\CashService;
use App\Modules\Club\ClubRepository;
use App\Modules\Fiscal\FiscalJournal;
use App\Modules\Members\MemberService;
use App\Modules\Orders\BusinessDay;
use App\Modules\Orders\OfflineContext;
use App\Modules\Orders\OrderRepository;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Payments\TicketRepository;
use PDOException;

/**
 * Sprint 23: waarborgen (herbruikbare bekers, flessen, bakken).
 *
 * Verkoop = een gewone ticketregel met is_deposit (geen omzet). Teruggave en afboeken staan in
 * POS_deposit_returns: een teruggave gaat cash uit de lade en/of als vakjes op het saldo van een
 * lid; afboeken (niet teruggebracht) maakt van de waarborg inkomsten. Saldo per artikel =
 * uitgegeven − teruggenomen − afgeboekt.
 */
final class DepositService
{
    private const MAX_LINES = 20;
    private const MAX_QTY = 10_000;

    public function __construct(
        private Database $db,
        private OrderRepository $orders,
        private OrganizationRepository $organizations,
        private TicketRepository $tickets,
        private CashService $cash,
        private CashRepository $cashRepo,
        private FiscalJournal $journal,
        private ClubRepository $club,
        private MemberService $members,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    // ---------------------------------------------------------------- teruggave aan de kassa

    /**
     * @param array<string, mixed> $data return_uuid, lines[{variant_id, quantity}], member_id? (vakjes op het saldo), reason?
     * @return array<string, mixed>
     */
    public function giveBack(array $device, array $staff, array $data, ?OfflineContext $offline = null): array
    {
        if ($offline === null && !in_array(Permission::PAYMENTS_TAKE, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht om waarborgen terug te geven.');
        }
        if ($offline !== null && !in_array(Permission::PAYMENTS_TAKE, $staff['permissions'], true)) {
            $offline->flag('permission', ['permission' => Permission::PAYMENTS_TAKE, 'user_id' => $staff['id']]);
        }
        $in = new Input($data);
        $uuid = strtolower((string) $in->string('return_uuid', true, 36));
        $rawLines = $in->list('lines', true, self::MAX_LINES) ?? [];
        $memberId = $in->int('member_id', false, 1);
        $reason = $in->string('reason', false, 200);
        $in->validate();
        if (!Uuid::isValid($uuid)) {
            throw ValidationException::field('return_uuid', 'Ongeldig nummer.');
        }
        if ($offline !== null && $memberId !== null) {
            throw ValidationException::field('member_id', 'Zonder verbinding alleen cash terug.');
        }
        $org = (int) $device['organization_id'];
        $loc = (int) $device['location_id'];
        if (($replay = $this->replay($org, $loc, $uuid)) !== null) {
            return $replay;
        }
        $lines = $this->priceLines($org, $loc, $rawLines);
        $amount = array_sum(array_column($lines, 'amount_cents'));
        if ($amount <= 0) {
            throw ValidationException::field('lines', 'Deze waarborg heeft geen bedrag.');
        }

        // Vakjes op het saldo van een lid: zoveel hele vakjes als kan, de rest cash.
        $tokens = null;
        $tokenCents = 0;
        if ($memberId !== null) {
            if (!$this->members->settings($org)['digital_tokens']) {
                throw ValidationException::field('member_id', 'De digitale drankkaart staat uit (Beheer → Vereniging → Leden).');
            }
            $value = $this->club->tokenValue($org, $loc);
            if ($value === null) {
                throw ValidationException::field('member_id', 'De drankkaart wordt in deze vestiging niet gebruikt (Beheer → Start).');
            }
            $member = $this->members->find($org, $memberId);
            if ($member === null || $member['status'] === 'anonymized') {
                throw ValidationException::field('member_id', 'Onbekend lid.');
            }
            $count = intdiv($amount, $value);
            if ($count === 0) {
                throw ValidationException::field('member_id', sprintf('%s is minder dan één vakje (%s). Geef dit cash terug.', self::euro($amount), self::euro($value)));
            }
            [$tokens, $tokenCents] = [$count, $count * $value];
        }
        $cash = $amount - $tokenCents;
        $businessDate = $offline?->businessDate ?? $this->openBusinessDate($device);
        $eventId = $this->club->activeEvent($org, $loc)['id'] ?? null;
        $now = SystemClock::toDb($this->clock->now());

        try {
            $id = $this->db->transaction(function () use ($device, $staff, $org, $loc, $uuid, $lines, $amount, $cash, $tokens, $tokenCents, $memberId, $reason, $businessDate, $eventId, $now, $offline): int {
                $position = $this->journal->reserve($org, $loc);
                if ($this->findByUuid($uuid) !== null) {
                    return -1;
                }
                $movementId = null;
                if ($cash > 0) {
                    $session = $offline === null ? $this->cash->requireOpen($device, true) : $this->cash->openFor($device, true);
                    if ($session === null) {
                        $offline?->flag('no_drawer', ['cash_cents' => -$cash]);
                    } else {
                        if ($offline === null && $this->cash->expected($org, (int) $session['id']) - $cash < 0) {
                            throw HttpException::conflict('drawer_insufficient', 'Er zit niet genoeg geld in de lade om deze waarborg terug te geven.');
                        }
                        $movementId = $this->cashRepo->insertMovement($org, (int) $session['id'], 'deposit_return', -$cash, null, 'Waarborg terug', (int) $staff['id'], null, $eventId);
                    }
                }
                $this->db->query(
                    'INSERT INTO POS_deposit_returns (uuid, organization_id, location_id, business_date, kind, amount_cents, cash_cents, member_id, tokens, token_cents, cash_movement_id, event_id,
                                                      user_id, device_id, reason, offline_ref, occurred_at, created_at)
                     VALUES (?, ?, ?, ?, \'return\', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [Uuid::toBinary($uuid), $org, $loc, $businessDate, $amount, $cash, $tokens !== null ? $memberId : null, $tokens, $tokenCents, $movementId, $eventId,
                        $staff['id'], $device['id'], $reason, $offline?->offlineRef, $offline !== null ? SystemClock::toDb($offline->occurredAt) : $now, $now],
                );
                $id = (int) $this->db->pdo()->lastInsertId();
                $this->insertLines($org, $id, $lines);
                if ($tokens !== null) {
                    $this->members->moveTokens($org, (int) $memberId, 'deposit', $tokens, null, (int) $staff['id'], (int) $device['id'], 'Waarborg terug');
                }
                $this->journal->append($position, 'deposit.return', $id, [
                    'amount_cents' => $amount, 'cash_cents' => $cash, 'tokens' => $tokens, 'member_id' => $tokens !== null ? $memberId : null,
                    'lines' => array_map(static fn (array $l): array => ['variant_id' => $l['variant_id'], 'quantity' => $l['quantity'], 'unit_cents' => $l['unit_cents']], $lines),
                    'user_id' => $staff['id'],
                ]);
                $this->audit->record($org, 'deposit.return', $loc, (int) $staff['id'], (int) $device['id'], 'deposit_return', $id, [
                    'amount_cents' => $amount, 'cash_cents' => $cash, 'tokens' => $tokens, 'offline_ref' => $offline?->offlineRef,
                ]);

                return $id;
            });
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000' || $this->findByUuid($uuid) === null) {
                throw $e;
            }
            $id = -1;
        }
        if ($id === -1) {
            return $this->replay($org, $loc, $uuid) ?? throw HttpException::conflict('return_reused', 'Deze teruggave hoort bij een andere vestiging.');
        }

        return $this->view($org, $id) + ['replayed' => false];
    }

    // ---------------------------------------------------------------- beheer

    /**
     * Saldo per waarborgartikel in een vestiging (optioneel binnen één evenement).
     *
     * @return array{items: list<array<string, mixed>>, totals: array<string, int>, recent: list<array<string, mixed>>}
     */
    public function overview(int $org, int $loc, ?int $eventId = null): array
    {
        $items = [];
        foreach ($this->db->query(
            "SELECT v.id, p.name AS product_name, v.name AS variant_name, v.price_cents, s.price_cents AS location_price_cents, p.status, v.status AS variant_status
               FROM POS_product_variants v JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
               LEFT JOIN POS_variant_location_settings s ON s.organization_id = v.organization_id AND s.variant_id = v.id AND s.location_id = ?
              WHERE v.organization_id = ? AND p.is_deposit = 1 ORDER BY p.sort_order, p.name, v.sort_order, v.id",
            [$loc, $org],
        )->fetchAll() as $r) {
            $items[(int) $r['id']] = [
                'variant_id' => (int) $r['id'], 'name' => self::name($r['product_name'], $r['variant_name']),
                'price_cents' => (int) ($r['location_price_cents'] ?? $r['price_cents']),
                'active' => $r['status'] === 'active' && $r['variant_status'] === 'active',
                'issued_qty' => 0, 'issued_cents' => 0, 'returned_qty' => 0, 'returned_cents' => 0,
                'written_off_qty' => 0, 'written_off_cents' => 0, 'outstanding_qty' => 0, 'outstanding_cents' => 0,
            ];
        }
        $eventSql = $eventId !== null ? ' AND t.event_id = ?' : '';
        foreach ($this->db->query(
            "SELECT ol.variant_id, SUM(IF(t.ticket_type = 'refund', -tl.quantity, tl.quantity)) q, SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)) c
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.location_id = ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_deposit = 1$eventSql
              GROUP BY ol.variant_id",
            array_merge([$org, $loc], $eventId !== null ? [$eventId] : []),
        )->fetchAll() as $r) {
            if (isset($items[(int) $r['variant_id']])) {
                $items[(int) $r['variant_id']]['issued_qty'] = (int) $r['q'];
                $items[(int) $r['variant_id']]['issued_cents'] = (int) $r['c'];
            }
        }
        $eventSql = $eventId !== null ? ' AND d.event_id = ?' : '';
        foreach ($this->db->query(
            "SELECT l.variant_id, d.kind, SUM(l.quantity) q, SUM(l.amount_cents) c
               FROM POS_deposit_return_lines l JOIN POS_deposit_returns d ON d.organization_id = l.organization_id AND d.id = l.return_id
              WHERE d.organization_id = ? AND d.location_id = ?$eventSql GROUP BY l.variant_id, d.kind",
            array_merge([$org, $loc], $eventId !== null ? [$eventId] : []),
        )->fetchAll() as $r) {
            if (isset($items[(int) $r['variant_id']])) {
                $key = $r['kind'] === 'return' ? 'returned' : 'written_off';
                $items[(int) $r['variant_id']][$key . '_qty'] = (int) $r['q'];
                $items[(int) $r['variant_id']][$key . '_cents'] = (int) $r['c'];
            }
        }
        $totals = ['issued_cents' => 0, 'returned_cents' => 0, 'written_off_cents' => 0, 'outstanding_cents' => 0];
        foreach ($items as $k => $i) {
            $items[$k]['outstanding_qty'] = $i['issued_qty'] - $i['returned_qty'] - $i['written_off_qty'];
            $items[$k]['outstanding_cents'] = $i['issued_cents'] - $i['returned_cents'] - $i['written_off_cents'];
            foreach (array_keys($totals) as $t) {
                $totals[$t] += $items[$k][$t];
            }
        }
        $recent = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'kind' => $r['kind'], 'business_date' => $r['business_date'], 'occurred_at' => $r['occurred_at'],
            'amount_cents' => (int) $r['amount_cents'], 'cash_cents' => (int) $r['cash_cents'], 'tokens' => $r['tokens'] !== null ? (int) $r['tokens'] : null,
            'member' => $r['member_name'], 'by' => $r['by_name'], 'device' => $r['device_name'], 'reason' => $r['reason'], 'event' => $r['event_name'], 'offline_ref' => $r['offline_ref'],
            'items' => (string) $r['items'],
        ], $this->db->query(
            "SELECT d.id, d.kind, d.business_date, d.occurred_at, d.amount_cents, d.cash_cents, d.tokens, d.reason, d.offline_ref,
                    TRIM(CONCAT(COALESCE(m.first_name, ''), ' ', COALESCE(m.last_name, ''))) AS member_name, u.display_name AS by_name, dv.name AS device_name, e.name AS event_name,
                    (SELECT GROUP_CONCAT(CONCAT(l.quantity, ' × ', l.product_name) ORDER BY l.id SEPARATOR ', ') FROM POS_deposit_return_lines l WHERE l.organization_id = d.organization_id AND l.return_id = d.id) AS items
               FROM POS_deposit_returns d
               LEFT JOIN POS_members m ON m.organization_id = d.organization_id AND m.id = d.member_id
               LEFT JOIN POS_users u ON u.organization_id = d.organization_id AND u.id = d.user_id
               LEFT JOIN POS_devices dv ON dv.organization_id = d.organization_id AND dv.id = d.device_id
               LEFT JOIN POS_events e ON e.organization_id = d.organization_id AND e.id = d.event_id
              WHERE d.organization_id = ? AND d.location_id = ?" . ($eventId !== null ? ' AND d.event_id = ?' : '') . '
              ORDER BY d.id DESC LIMIT 50',
            array_merge([$org, $loc], $eventId !== null ? [$eventId] : []),
        )->fetchAll());

        return ['items' => array_values($items), 'totals' => $totals, 'recent' => $recent];
    }

    /**
     * Niet-teruggebrachte waarborgen afboeken: het bedrag wordt inkomsten. Hoogstens wat nog
     * uitstaat; per stuk het gemiddelde van wat uitstaat (de prijs kan intussen veranderd zijn).
     *
     * @param array<string, mixed> $data lines[{variant_id, quantity}], reason, event_id?
     * @return array<string, mixed>
     */
    public function writeOff(int $org, int $loc, int $userId, array $data): array
    {
        $in = new Input($data);
        $rawLines = $in->list('lines', true, self::MAX_LINES) ?? [];
        $reason = $in->string('reason', true, 200, 3);
        $eventId = $in->int('event_id', false, 1);
        $in->validate();
        if ($eventId !== null && $this->db->query('SELECT 1 FROM POS_events WHERE organization_id = ? AND id = ?', [$org, $eventId])->fetchColumn() === false) {
            throw ValidationException::field('event_id', 'Onbekend evenement.');
        }
        $location = $this->organizations->findLocation($org, $loc) ?? throw HttpException::notFound();
        $overview = $this->overview($org, $loc, $eventId);
        $byId = array_column($overview['items'], null, 'variant_id');
        $lines = [];
        $errors = [];
        foreach ($rawLines as $i => $raw) {
            $li = new Input(is_array($raw) ? $raw : []);
            $variantId = $li->int('variant_id', true, 1);
            $qty = $li->int('quantity', true, 1, self::MAX_QTY);
            try {
                $li->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors["lines.$i.$f"] = $m;
                }
                continue;
            }
            $item = $byId[$variantId] ?? null;
            if ($item === null) {
                $errors["lines.$i.variant_id"] = 'Geen waarborgartikel.';
                continue;
            }
            if ($qty > $item['outstanding_qty'] || $item['outstanding_cents'] <= 0) {
                $errors["lines.$i.quantity"] = sprintf('Van "%s" staan er nog %d uit.', $item['name'], max(0, $item['outstanding_qty']));
                continue;
            }
            $unit = intdiv($item['outstanding_cents'], $item['outstanding_qty']);
            $lines[] = ['variant_id' => (int) $variantId, 'product_name' => $item['name'], 'quantity' => (int) $qty, 'unit_cents' => $unit, 'amount_cents' => $unit * $qty];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $amount = array_sum(array_column($lines, 'amount_cents'));
        if ($lines === [] || $amount <= 0) {
            throw ValidationException::field('lines', 'Niets om af te boeken.');
        }
        $now = $this->clock->now();
        $businessDate = BusinessDay::for($now, (string) $location['timezone'], (string) $location['business_day_starts_at']);
        $id = $this->db->transaction(function () use ($org, $loc, $userId, $lines, $amount, $reason, $eventId, $businessDate, $now): int {
            $this->db->query(
                'INSERT INTO POS_deposit_returns (uuid, organization_id, location_id, business_date, kind, amount_cents, event_id, user_id, reason, occurred_at, created_at)
                 VALUES (?, ?, ?, ?, \'write_off\', ?, ?, ?, ?, ?, ?)',
                [Uuid::toBinary(Uuid::v7()), $org, $loc, $businessDate, $amount, $eventId, $userId, $reason, SystemClock::toDb($now), SystemClock::toDb($now)],
            );
            $id = (int) $this->db->pdo()->lastInsertId();
            $this->insertLines($org, $id, $lines);
            $this->audit->record($org, 'deposit.write_off', $loc, $userId, null, 'deposit_return', $id, ['amount_cents' => $amount, 'reason' => $reason, 'event_id' => $eventId]);

            return $id;
        });

        return $this->view($org, $id);
    }

    /** Waarborgen in een periode (voor het jaaroverzicht): ontvangen, terug, afgeboekt. @return array<string, int> */
    public function periodTotals(int $org, array $locationIds, string $from, string $to): array
    {
        if ($locationIds === []) {
            return ['issued_cents' => 0, 'returned_cents' => 0, 'written_off_cents' => 0];
        }
        $in = implode(',', array_fill(0, count($locationIds), '?'));
        $issued = (int) $this->db->query(
            "SELECT COALESCE(SUM(IF(t.ticket_type = 'refund', -tl.total_cents, tl.total_cents)), 0)
               FROM POS_ticket_lines tl JOIN POS_tickets t ON t.organization_id = tl.organization_id AND t.id = tl.ticket_id
               JOIN POS_order_lines ol ON ol.organization_id = tl.organization_id AND ol.id = tl.order_line_id
              WHERE t.organization_id = ? AND t.location_id IN ($in) AND t.business_date BETWEEN ? AND ? AND t.ticket_type IN ('sale', 'refund') AND ol.is_deposit = 1",
            array_merge([$org], $locationIds, [$from, $to]),
        )->fetchColumn();
        $out = ['issued_cents' => $issued, 'returned_cents' => 0, 'written_off_cents' => 0];
        foreach ($this->db->query(
            "SELECT kind, SUM(amount_cents) a FROM POS_deposit_returns WHERE organization_id = ? AND location_id IN ($in) AND business_date BETWEEN ? AND ? GROUP BY kind",
            array_merge([$org], $locationIds, [$from, $to]),
        )->fetchAll() as $r) {
            $out[$r['kind'] === 'return' ? 'returned_cents' : 'written_off_cents'] = (int) $r['a'];
        }

        return $out;
    }

    // ---------------------------------------------------------------- intern

    /**
     * @param list<mixed> $rawLines
     * @return list<array{variant_id: int, product_name: string, quantity: int, unit_cents: int, amount_cents: int}>
     */
    private function priceLines(int $org, int $loc, array $rawLines): array
    {
        if ($rawLines === []) {
            throw ValidationException::field('lines', 'Kies minstens één waarborg.');
        }
        $lines = [];
        $errors = [];
        foreach ($rawLines as $i => $raw) {
            $li = new Input(is_array($raw) ? $raw : []);
            $variantId = $li->int('variant_id', true, 1);
            $qty = $li->int('quantity', true, 1, 999);
            try {
                $li->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors["lines.$i.$f"] = $m;
                }
                continue;
            }
            $v = $this->orders->variantForSale($org, (int) $variantId, $loc);
            if ($v === null || (int) $v['is_deposit'] !== 1) {
                $errors["lines.$i.variant_id"] = 'Geen waarborgartikel.';
                continue;
            }
            if (isset($lines[(int) $variantId])) {
                $errors["lines.$i.variant_id"] = 'Dubbele regel.';
                continue;
            }
            // Wat de gast vandaag betaalt, krijgt hij terug (prijs van deze vestiging).
            $unit = $v['location_price_cents'] !== null ? (int) $v['location_price_cents'] : (int) $v['price_cents'];
            $lines[(int) $variantId] = ['variant_id' => (int) $variantId, 'product_name' => self::name((string) $v['product_name'], $v['variant_name']), 'quantity' => (int) $qty,
                'unit_cents' => $unit, 'amount_cents' => $unit * $qty];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return array_values($lines);
    }

    /** @param list<array<string, mixed>> $lines */
    private function insertLines(int $org, int $returnId, array $lines): void
    {
        foreach ($lines as $l) {
            $this->db->query(
                'INSERT INTO POS_deposit_return_lines (organization_id, return_id, variant_id, product_name, quantity, unit_cents, amount_cents) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$org, $returnId, $l['variant_id'], mb_substr($l['product_name'], 0, 100), $l['quantity'], $l['unit_cents'], $l['amount_cents']],
            );
        }
    }

    /** @return array<string, mixed>|null */
    public function findByUuid(string $uuid): ?array
    {
        $row = $this->db->query('SELECT id, organization_id, location_id FROM POS_deposit_returns WHERE uuid = ?', [Uuid::toBinary($uuid)])->fetch();

        return $row === false ? null : ['id' => (int) $row['id'], 'organization_id' => (int) $row['organization_id'], 'location_id' => (int) $row['location_id']];
    }

    /** @return array<string, mixed>|null */
    private function replay(int $org, int $loc, string $uuid): ?array
    {
        $existing = $this->findByUuid($uuid);
        if ($existing === null) {
            return null;
        }
        if ($existing['organization_id'] !== $org || $existing['location_id'] !== $loc) {
            throw HttpException::conflict('return_reused', 'Deze teruggave hoort bij een andere vestiging.');
        }

        return $this->view($org, $existing['id']) + ['replayed' => true];
    }

    /** @return array<string, mixed> */
    public function view(int $org, int $id): array
    {
        $d = $this->db->query('SELECT * FROM POS_deposit_returns WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();
        if ($d === false) {
            throw HttpException::notFound();
        }
        $balance = null;
        if ($d['member_id'] !== null) {
            $balance = (int) ($this->members->find($org, (int) $d['member_id'])['token_balance'] ?? 0);
        }

        return [
            'id' => (int) $d['id'], 'uuid' => Uuid::toString($d['uuid']), 'kind' => $d['kind'], 'business_date' => $d['business_date'],
            'amount_cents' => (int) $d['amount_cents'], 'cash_cents' => (int) $d['cash_cents'],
            'member_id' => $d['member_id'] !== null ? (int) $d['member_id'] : null, 'tokens' => $d['tokens'] !== null ? (int) $d['tokens'] : null,
            'token_cents' => (int) $d['token_cents'], 'member_balance' => $balance, 'reason' => $d['reason'], 'occurred_at' => $d['occurred_at'],
            'lines' => array_map(static fn (array $l): array => ['variant_id' => (int) $l['variant_id'], 'name' => $l['product_name'], 'quantity' => (int) $l['quantity'],
                'unit_cents' => (int) $l['unit_cents'], 'amount_cents' => (int) $l['amount_cents']],
                $this->db->query('SELECT variant_id, product_name, quantity, unit_cents, amount_cents FROM POS_deposit_return_lines WHERE organization_id = ? AND return_id = ? ORDER BY id', [$org, $id])->fetchAll()),
        ];
    }

    /** Bedrijfsdag van nu; 409 als die al met een Z-rapport is afgesloten (zoals afrekenen). */
    private function openBusinessDate(array $device): string
    {
        $location = $this->organizations->findLocation((int) $device['organization_id'], (int) $device['location_id']) ?? throw HttpException::notFound();
        $date = BusinessDay::for($this->clock->now(), (string) $location['timezone'], (string) $location['business_day_starts_at']);
        if ($this->tickets->zExists((int) $device['location_id'], $date)) {
            throw HttpException::conflict('day_closed', 'Deze bedrijfsdag is al afgesloten met een Z-rapport. Waarborgen teruggeven kan weer vanaf de volgende bedrijfsdag.');
        }

        return $date;
    }

    private static function name(string $product, ?string $variant): string
    {
        return $variant !== null && $variant !== '' ? $product . ' ' . $variant : $product;
    }

    private static function euro(int $cents): string
    {
        return '€ ' . number_format($cents / 100, 2, ',', '.');
    }
}
