<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Core\Uuid;
use App\Modules\Access\AccessRepository;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Payments\CheckoutService;
use App\Modules\Payments\TicketRepository;
use App\Modules\Users\UserRepository;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Sprint 21A: wat een kassa zonder internet deed, wordt achteraf doorgestuurd.
 *
 * Het toestel stuurt zijn wachtrij in de volgorde waarin het gebeurde: "send" (bestelling of
 * extra regels) en "pay" (afrekening, cash of kaart manueel). Elke handeling heeft de UUID die het
 * toestel al gaf (batch_uuid / ticket_uuid), dus twee keer doorsturen boekt niets dubbel.
 *
 * Uitgangspunt: het geld is ontvangen. Wat de gewone kassa zou weigeren, wordt toch geboekt en
 * gemarkeerd (POS_offline_issues, status "flagged"). Alleen wat echt niet geboekt kán worden (een
 * onbekend product, een onbekende medewerker, bedragen die niet kloppen) wordt "rejected": dan
 * blijft het volledige pakket bewaard zodat een manager het met de hand kan boeken.
 */
final class OfflineSyncService
{
    public const MAX_OPS = 50;
    /** Klok van het toestel iets voor: tolerantie. */
    private const FUTURE_SECONDS = 300;

    public function __construct(
        private Database $db,
        private OrderService $orders,
        private CheckoutService $checkout,
        private OrderRepository $orderRepo,
        private TicketRepository $tickets,
        private OrganizationRepository $organizations,
        private UserRepository $users,
        private AccessRepository $access,
        private AuditLogger $audit,
        private ClockInterface $clock,
        private \App\Modules\Deposits\DepositService $deposits,
    ) {
    }

    /**
     * @param array<string, mixed> $data {ops: [...]}
     * @return array{results: list<array<string, mixed>>, pending: int}
     */
    public function sync(array $device, array $data): array
    {
        $in = new Input($data);
        $ops = $in->list('ops', true, self::MAX_OPS) ?? [];
        $in->validate();
        $results = [];
        $offlineLogins = [];
        foreach ($ops as $op) {
            try {
                $results[] = $result = $this->one($device, is_array($op) ? $op : []);
                // Sprint 21B: wie zonder internet met zijn PIN aanmeldde (op het toestel gecontroleerd).
                if (is_array($op) && ($op['offline_login'] ?? false) === true && is_int($op['user_id'] ?? null) && empty($result['replayed'])) {
                    $offlineLogins[$op['user_id']] = ($offlineLogins[$op['user_id']] ?? 0) + 1;
                }
            } catch (Throwable $e) {
                // Onverwachte fout (bv. database): de rest later opnieuw, in dezelfde volgorde.
                if ($results === []) {
                    throw $e;
                }
                break;
            }
        }

        foreach ($offlineLogins as $userId => $count) {
            if ($this->users->find((int) $device['organization_id'], (int) $userId) !== null) {
                $this->audit->record((int) $device['organization_id'], 'auth.pin.offline', (int) $device['location_id'], (int) $userId, (int) $device['id'], 'user', (int) $userId, ['operations' => $count]);
            }
        }

        return ['results' => $results, 'pending' => count($ops) - count($results)];
    }

    /** @param array<string, mixed> $op @return array<string, mixed> */
    private function one(array $device, array $op): array
    {
        $type = $op['type'] ?? null;
        $id = is_string($op['id'] ?? null) ? strtolower($op['id']) : '';
        if (!in_array($type, ['send', 'pay', 'deposit'], true) || !Uuid::isValid($id)) {
            return ['id' => $id, 'status' => 'rejected', 'message' => 'Ongeldige handeling.'];
        }
        $org = (int) $device['organization_id'];

        // Al verwerkt (tweede poging)?
        $issue = $this->db->query('SELECT status FROM POS_offline_issues WHERE op_uuid = ? AND organization_id = ?', [Uuid::toBinary($id), $org])->fetchColumn();
        if ($issue === 'rejected') {
            return ['id' => $id, 'status' => 'rejected', 'replayed' => true];
        }
        if ($type === 'send' && ($batch = $this->orderRepo->findBatchByUuid(Uuid::toBinary($id))) !== null) {
            return ['id' => $id, 'status' => $batch['organization_id'] === $org ? 'done' : 'rejected', 'replayed' => true];
        }
        if ($type === 'deposit' && ($done = $this->deposits->findByUuid($id)) !== null) {
            return ['id' => $id, 'status' => $done['organization_id'] === $org ? 'done' : 'rejected', 'replayed' => true];
        }
        if ($type === 'pay' && ($ticket = $this->tickets->findByUuid(Uuid::toBinary($id))) !== null) {
            return ['id' => $id, 'status' => $ticket['organization_id'] === $org ? 'done' : 'rejected', 'replayed' => true, 'ticket_number' => (int) $ticket['number']];
        }

        $ref = is_string($op['offline_ref'] ?? null) && preg_match('/^[A-Za-z0-9-]{1,20}$/', $op['offline_ref']) === 1 ? $op['offline_ref'] : null;
        $ctx = $this->context($device, $op, $ref);
        $userId = is_int($op['user_id'] ?? null) ? $op['user_id'] : 0;
        $user = $userId > 0 ? $this->users->find($org, $userId) : null;
        if ($user === null) {
            return $this->reject($device, $op, $id, $ctx, 'unknown_staff', 'Onbekende medewerker.');
        }
        if ($user['status'] !== 'active') {
            $ctx->flag('staff_inactive', ['user_id' => $userId]);
        }
        $locations = $this->access->locationsForUser($org, $userId);
        if (($op['offline_login'] ?? false) === true) {
            // Sprint 21B: eigenaars en managers kunnen niet offline aanmelden; gebeurde het toch
            // (oude of aangepaste kassa), dan boeken en laten nakijken.
            foreach ($locations as $location) {
                if (in_array($location['role_code'], \App\Services\Security\PinHasher::ELEVATED_ROLES, true)) {
                    $ctx->flag('permission', ['permission' => 'offline_login', 'user_id' => $userId]);
                    break;
                }
            }
        }
        $staff = [
            'id' => $userId,
            'display_name' => (string) $user['display_name'],
            'permissions' => $locations[$device['location_id']]['permissions'] ?? [],
        ];

        return match ($type) {
            'send' => $this->send($device, $staff, $op, $id, $ctx),
            'pay' => $this->pay($device, $staff, $op, $id, $ctx),
            default => $this->deposit($device, $staff, $op, $id, $ctx),
        };
    }

    // ---------------------------------------------------------------- waarborg terug (Sprint 23)

    /** @param array<string, mixed> $op @return array<string, mixed> */
    private function deposit(array $device, array $staff, array $op, string $id, OfflineContext $ctx): array
    {
        $data = ['return_uuid' => $id, 'lines' => is_array($op['lines'] ?? null) ? $op['lines'] : []];
        try {
            $out = $this->deposits->giveBack($device, $staff, $data, $ctx);
        } catch (ValidationException $e) {
            return $this->reject($device, $op, $id, $ctx, 'invalid', $this->firstError($e));
        } catch (HttpException $e) {
            if ($e->status() >= 500) {
                throw $e;
            }
            return $this->reject($device, $op, $id, $ctx, $e->errorCode(), $e->getMessage());
        }
        // total_cents van de kassa = wat de gast terugkreeg; de prijs kan intussen veranderd zijn.
        $given = is_int($op['total_cents'] ?? null) ? $op['total_cents'] : null;
        if ($given !== null && $given !== (int) $out['cash_cents']) {
            $ctx->flag('amount_mismatch', ['charged_cents' => $given, 'ticket_cents' => (int) $out['cash_cents']]);
        }
        $this->flagged($device, $op, $id, $ctx, null, null);

        return ['id' => $id, 'status' => $ctx->flags() === [] ? 'done' : 'flagged'];
    }

    // ---------------------------------------------------------------- bestellen

    /** @param array<string, mixed> $op @return array<string, mixed> */
    private function send(array $device, array $staff, array $op, string $id, OfflineContext $ctx): array
    {
        $orderUuid = is_string($op['order_uuid'] ?? null) && Uuid::isValid($op['order_uuid']) ? $this->resolve((int) $device['organization_id'], strtolower($op['order_uuid'])) : '';
        $meta = is_array($op['order'] ?? null) ? $op['order'] : [];
        $payload = ['batch_uuid' => $id, 'order' => $meta, 'lines' => is_array($op['lines'] ?? null) ? $op['lines'] : []];
        try {
            try {
                $view = $this->orders->send($device, $staff, $orderUuid, $payload, $ctx);
            } catch (HttpException $e) {
                if (in_array($e->errorCode(), ['order_closed', 'order_merged'], true)) {
                    // Intussen afgesloten (of samengevoegd) door een ander toestel: een nieuwe rekening op die tafel.
                    $ctx->flag('order_closed', ['order_uuid' => $orderUuid]);
                    $view = $this->sendNewOrder($device, $staff, $orderUuid, $payload, $ctx);
                } elseif ($e->errorCode() === 'table_occupied') {
                    $view = $this->sendNewOrder($device, $staff, $orderUuid, $payload, $ctx);
                } else {
                    throw $e;
                }
            }
        } catch (ValidationException $e) {
            return $this->reject($device, $op, $id, $ctx, 'invalid', $this->firstError($e));
        } catch (HttpException $e) {
            if ($e->status() >= 500) {
                throw $e;
            }
            return $this->reject($device, $op, $id, $ctx, $e->errorCode(), $e->getMessage());
        }
        $orderId = $this->orderRepo->findOrderByUuid((int) $device['organization_id'], Uuid::toBinary((string) $view['uuid']));
        $this->flagged($device, $op, $id, $ctx, null, $orderId !== null ? (int) $orderId['id'] : null);

        return ['id' => $id, 'status' => $ctx->flags() === [] ? 'done' : 'flagged', 'order_uuid' => $view['uuid'] ?? null];
    }

    /**
     * De tafel is bezet door een rekening van een ander toestel: een ander deel van de tafel (5B),
     * of, als dat niet kan, een rekening aan de toog met de tafel in de naam. Nooit samenvoegen.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function sendNewOrder(array $device, array $staff, string $orderUuid, array $payload, OfflineContext $ctx): array
    {
        $meta = $payload['order'];
        $alias = self::alias($orderUuid);
        if (($meta['order_type'] ?? null) === 'table') {
            foreach (OrderService::PARTS as $part) {
                if ($part === ($meta['table_part'] ?? 'A')) {
                    continue;
                }
                try {
                    $view = $this->orders->send($device, $staff, $alias, ['order' => ['table_part' => $part] + $meta] + $payload, $ctx);
                    $ctx->flag('table_conflict', ['table_id' => $meta['table_id'] ?? null, 'table_part' => $part]);

                    return $view;
                } catch (HttpException $e) {
                    if ($e->errorCode() !== 'table_occupied') {
                        throw $e;
                    }
                } catch (ValidationException) {
                    break; // tafel niet (meer) te splitsen
                }
            }
        }
        $label = 'Offline' . (isset($meta['table_id']) && is_int($meta['table_id']) ? ' tafel ' . $this->tableName($device, $meta['table_id']) : '');
        $ctx->flag('table_conflict', ['table_id' => $meta['table_id'] ?? null, 'table_part' => null]);

        return $this->orders->send($device, $staff, $alias, ['order' => ['order_type' => 'counter', 'label' => mb_substr($label, 0, 30)]] + $payload, $ctx);
    }

    /**
     * Vaste vervang-UUID voor een offline rekening die niet op haar eigen UUID kon (tafel bezet,
     * intussen afgesloten). Een volgende ronde van dezelfde offline rekening komt zo op dezelfde
     * vervangrekening terecht, ook na een tweede poging.
     */
    public static function alias(string $orderUuid): string
    {
        $h = hash('sha256', 'horecapos-offline|' . strtolower($orderUuid));
        $h[12] = '8';
        $h[16] = dechex(8 | (hexdec($h[16]) & 3));

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }

    /** Volgt de vervang-UUID's zolang die al bestaan. */
    private function resolve(int $org, string $orderUuid): string
    {
        for ($i = 0; $i < 5; $i++) {
            $alias = self::alias($orderUuid);
            if ($this->orderRepo->findOrderByUuid($org, Uuid::toBinary($alias)) === null) {
                break;
            }
            $orderUuid = $alias;
        }

        return $orderUuid;
    }

    // ---------------------------------------------------------------- afrekenen

    /** @param array<string, mixed> $op @return array<string, mixed> */
    private function pay(array $device, array $staff, array $op, string $id, OfflineContext $ctx): array
    {
        $org = (int) $device['organization_id'];
        $selection = [];
        foreach (is_array($op['lines'] ?? null) ? $op['lines'] : [] as $raw) {
            $raw = is_array($raw) ? $raw : [];
            $qty = is_int($raw['quantity'] ?? null) ? $raw['quantity'] : 0;
            $lineId = null;
            if (is_int($raw['order_line_id'] ?? null)) {
                $lineId = $raw['order_line_id'];
            } elseif (is_string($raw['line_uuid'] ?? null) && Uuid::isValid($raw['line_uuid'])) {
                $found = $this->db->query('SELECT id FROM POS_order_lines WHERE organization_id = ? AND uuid = ?', [$org, Uuid::toBinary($raw['line_uuid'])])->fetchColumn();
                $lineId = $found !== false ? (int) $found : null;
            }
            if ($lineId === null) {
                return $this->reject($device, $op, $id, $ctx, 'line_missing', 'Een regel van deze afrekening is niet bekend (bestelling niet doorgestuurd?).');
            }
            $selection[] = ['order_line_id' => $lineId, 'quantity' => $qty];
        }
        $payments = is_array($op['payments'] ?? null) ? $op['payments'] : [];
        $data = ['ticket_uuid' => $id, 'lines' => $selection, 'payments' => $payments];
        try {
            try {
                $ticket = $this->checkout->pay($device, $staff, $data, $ctx);
            } catch (HttpException $e) {
                if (!in_array($e->errorCode(), ['already_paid', 'order_closed'], true)) {
                    throw $e;
                }
                // Intussen (deels) betaald op een ander toestel. Het geld is ontvangen: boeken op een
                // kopie van de regels, gemarkeerd zodat een manager kan terugbetalen.
                $ctx->flag('double_paid', ['order_line_ids' => array_column($selection, 'order_line_id')]);
                $data['lines'] = $this->copyLines($device, $staff, $selection, $ctx);
                $ticket = $this->checkout->pay($device, $staff, $data, $ctx);
            }
        } catch (ValidationException $e) {
            return $this->reject($device, $op, $id, $ctx, 'invalid', $this->firstError($e));
        } catch (HttpException $e) {
            if ($e->status() >= 500) {
                throw $e;
            }
            return $this->reject($device, $op, $id, $ctx, $e->errorCode(), $e->getMessage());
        }
        $charged = is_int($op['total_cents'] ?? null) ? $op['total_cents'] : null;
        // total_cents van de kassa = wat de klant betaalde (na afronding cash op 5 cent).
        if ($charged !== null && $charged !== (int) $ticket['paid_cents']) {
            $ctx->flag('amount_mismatch', ['charged_cents' => $charged, 'ticket_cents' => (int) $ticket['paid_cents']]);
        }
        if ($ctx->kinds() !== []) {
            $this->db->query('UPDATE POS_tickets SET offline_flags = ? WHERE organization_id = ? AND id = ?', [mb_substr(implode(',', $ctx->kinds()), 0, 255), $org, (int) $ticket['id']]);
        }
        $this->flagged($device, $op, $id, $ctx, (int) $ticket['id'], null);

        return ['id' => $id, 'status' => $ctx->flags() === [] ? 'done' : 'flagged', 'ticket_number' => (int) $ticket['number']];
    }

    /**
     * Dezelfde regels opnieuw, op een nieuwe rekening aan de toog (zonder keukenbon).
     *
     * @param list<array{order_line_id: int, quantity: int}> $selection
     * @return list<array{order_line_id: int, quantity: int}>
     */
    private function copyLines(array $device, array $staff, array $selection, OfflineContext $ctx): array
    {
        $org = (int) $device['organization_id'];
        $lines = [];
        $map = [];
        foreach ($selection as $s) {
            $l = $this->db->query(
                'SELECT l.variant_id, l.quantity, l.unit_price_cents, l.modifiers_price_cents, l.note, o.location_id
                 FROM POS_order_lines l JOIN POS_orders o ON o.organization_id = l.organization_id AND o.id = l.order_id
                 WHERE l.organization_id = ? AND l.id = ?',
                [$org, $s['order_line_id']],
            )->fetch();
            if ($l === false || (int) $l['location_id'] !== (int) $device['location_id']) {
                throw ValidationException::field('lines', 'Onbekende regel.');
            }
            $mods = $this->db->query('SELECT modifier_id FROM POS_order_line_modifiers WHERE organization_id = ? AND line_id = ? ORDER BY modifier_id', [$org, $s['order_line_id']])->fetchAll(\PDO::FETCH_COLUMN);
            $uuid = Uuid::v7();
            $map[] = ['uuid' => $uuid, 'quantity' => $s['quantity'] > 0 ? $s['quantity'] : (int) $l['quantity']];
            $lines[] = [
                'uuid' => $uuid, 'variant_id' => (int) $l['variant_id'], 'quantity' => end($map)['quantity'],
                'modifier_ids' => array_map('intval', $mods), 'note' => $l['note'],
                'charged_unit_cents' => (int) $l['unit_price_cents'] + (int) $l['modifiers_price_cents'],
            ];
        }
        $copy = new OfflineContext($ctx->occurredAt, $ctx->businessDate, false, $ctx->offlineRef);
        $this->orders->send($device, $staff, Uuid::v7(), [
            'batch_uuid' => Uuid::v7(),
            'order' => ['order_type' => 'counter', 'label' => mb_substr('Offline ' . ($ctx->offlineRef ?? ''), 0, 30)],
            'lines' => $lines,
        ], $copy);
        $ctx->absorb($copy);
        $out = [];
        foreach ($map as $m) {
            $id = (int) $this->db->query('SELECT id FROM POS_order_lines WHERE organization_id = ? AND uuid = ?', [$org, Uuid::toBinary($m['uuid'])])->fetchColumn();
            $out[] = ['order_line_id' => $id, 'quantity' => $m['quantity']];
        }

        return $out;
    }

    // ---------------------------------------------------------------- hulp

    /** @param array<string, mixed> $op */
    private function context(array $device, array $op, ?string $ref): OfflineContext
    {
        $now = $this->clock->now();
        $at = null;
        if (is_string($op['occurred_at'] ?? null)) {
            try {
                $at = new DateTimeImmutable($op['occurred_at']);
            } catch (\Exception) {
                $at = null;
            }
        }
        $clockIssue = $at === null || $at->getTimestamp() > $now->getTimestamp() + self::FUTURE_SECONDS;
        $at = $clockIssue ? $now : $at->setTimezone(new DateTimeZone('UTC'));

        $location = $this->organizations->findLocation((int) $device['organization_id'], (int) $device['location_id']);
        if ($location === null) {
            throw HttpException::notFound();
        }
        $tz = (string) $location['timezone'];
        $start = (string) $location['business_day_starts_at'];
        $date = BusinessDay::for($at, $tz, $start);
        $late = null;
        if ($this->tickets->zExists((int) $device['location_id'], $date)) {
            // Beslissing 21-3: de dag is al afgesloten → de volgende open bedrijfsdag, met het echte tijdstip.
            $lastZ = (string) $this->db->query('SELECT MAX(business_date) FROM POS_z_reports WHERE location_id = ?', [$device['location_id']])->fetchColumn();
            $afterZ = (new DateTimeImmutable($lastZ))->modify('+1 day')->format('Y-m-d');
            $today = BusinessDay::for($now, $tz, $start);
            $late = ['sold_business_date' => $date, 'booked_business_date' => max($afterZ, $today)];
            $date = $late['booked_business_date'];
        }
        $ctx = new OfflineContext($at, $date, $now->getTimestamp() - $at->getTimestamp() <= OfflineContext::KITCHEN_FRESH_SECONDS, $ref);
        if ($clockIssue) {
            $ctx->flag('clock', ['device_time' => is_string($op['occurred_at'] ?? null) ? mb_substr($op['occurred_at'], 0, 40) : null]);
        }
        if ($late !== null) {
            $ctx->flag('late', $late);
        }

        return $ctx;
    }

    /** @param array<string, mixed> $op @return array<string, mixed> */
    private function reject(array $device, array $op, string $id, OfflineContext $ctx, string $code, string $message): array
    {
        $ctx->flag('rejected', ['code' => $code, 'message' => $message]);
        $this->writeIssue($device, $op, $id, 'rejected', $ctx, null, null);
        $this->audit->record((int) $device['organization_id'], 'offline.rejected', (int) $device['location_id'], is_int($op['user_id'] ?? null) ? $op['user_id'] : null, (int) $device['id'],
            null, null, ['op' => $op['type'], 'code' => $code, 'offline_ref' => $ctx->offlineRef]);

        return ['id' => $id, 'status' => 'rejected', 'message' => $message];
    }

    /** @param array<string, mixed> $op */
    private function flagged(array $device, array $op, string $id, OfflineContext $ctx, ?int $ticketId, ?int $orderId): void
    {
        if ($ctx->flags() !== []) {
            $this->writeIssue($device, $op, $id, 'flagged', $ctx, $ticketId, $orderId);
        }
    }

    /** @param array<string, mixed> $op */
    private function writeIssue(array $device, array $op, string $id, string $status, OfflineContext $ctx, ?int $ticketId, ?int $orderId): void
    {
        $amount = null;
        if ($op['type'] === 'pay' || $op['type'] === 'deposit') {
            $amount = is_int($op['total_cents'] ?? null) ? $op['total_cents'] : null;
        }
        $userId = is_int($op['user_id'] ?? null) && $this->users->find((int) $device['organization_id'], $op['user_id']) !== null ? $op['user_id'] : null;
        $this->db->query(
            'INSERT IGNORE INTO POS_offline_issues (organization_id, location_id, device_id, op_uuid, op_type, status, flags, details, payload, offline_ref, ticket_id, order_id, user_id, amount_cents, occurred_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $device['organization_id'], $device['location_id'], $device['id'], Uuid::toBinary($id), $op['type'], $status,
                mb_substr(implode(',', $ctx->kinds()), 0, 255),
                json_encode($ctx->flags(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
                $status === 'rejected' ? mb_substr((string) json_encode($op, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 60000) : null,
                $ctx->offlineRef, $ticketId, $orderId, $userId, $amount,
                SystemClock::toDb($ctx->occurredAt), SystemClock::toDb($this->clock->now()),
            ],
        );
    }

    private function tableName(array $device, int $tableId): string
    {
        $name = $this->db->query('SELECT name FROM POS_tables WHERE organization_id = ? AND id = ?', [$device['organization_id'], $tableId])->fetchColumn();

        return is_string($name) ? $name : (string) $tableId;
    }

    private function firstError(ValidationException $e): string
    {
        $errors = $e->errors();
        $field = (string) array_key_first($errors);

        return mb_substr($field . ': ' . (string) reset($errors), 0, 190);
    }
}
