<?php

declare(strict_types=1);

namespace App\Modules\Qr;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Core\Uuid;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Auth\EmailTokens;
use App\Modules\Billing\SubscriptionService;
use App\Modules\Catalog\DeviceCatalog;
use App\Modules\Orders\OrderRepository;
use App\Modules\Orders\OrderService;
use App\Services\Security\RateLimiter;
use App\Services\Security\SecretBox;

/**
 * Sprint 14 (S1–S7): bestellen via de QR-code op de tafel.
 *
 *  - Gast: menu en bestellen zonder account; de code in de link is het enige "sleutelwoord".
 *  - Kassa: de QR-bestelling aanvaarden (dan wordt ze een gewone verzending naar keuken en bar)
 *    of weigeren. Zonder verplichte bevestiging aanvaardt de kassa ze zelf bij het volgende
 *    ophalen (ook dan alleen als er een kassa open is).
 *  - Beheer: instellingen per vestiging, QR-codes per tafel (afdrukken, vervangen, uitzetten).
 */
final class QrService
{
    public const TOKEN_PREFIX = 'T';
    /** Sprint 15: QR-punt zonder tafel (toog, feesttent, evenement). */
    public const POINT_PREFIX = 'P';
    private const TOKEN_PURPOSE = 'qr-table';
    private const EXPIRE_MINUTES = 30;
    private const MAX_ITEMS = 20;
    /** Sprint 18 (B2): QR-bestellingen per uur per tafel/punt en IP-adres, en per IP-adres. */
    public const MAX_PER_TARGET_HOUR = 10;
    public const MAX_PER_IP_HOUR = 60;
    public const UNAVAILABLE = 'Bestellen via QR is momenteel niet beschikbaar. Bestel aan de toog.';

    public function __construct(
        private Database $db,
        private QrRepository $repo,
        private OrderService $orders,
        private OrderRepository $orderRepo,
        private DeviceCatalog $catalog,
        private SubscriptionService $subscriptions,
        private Authorizer $authz,
        private AuditLogger $audit,
        private SecretBox $secrets,
        private RateLimiter $limiter,
        private EmailTokens $links,
        private ClockInterface $clock,
        private \App\Modules\Club\ClubRepository $club,
    ) {
    }

    // ---------------------------------------------------------------- gast

    /**
     * De tafel bij een code. Een onbekende code telt als foute poging per IP-adres (raden gaat niet).
     *
     * @return array<string, mixed>
     */
    public function resolve(string $token, string $ip): array
    {
        if ($this->limiter->lockedFor('qr:bad:' . $ip) > 0) {
            throw new HttpException(429, 'too_many_requests', 'Te veel pogingen. Probeer later opnieuw.');
        }
        $t = null;
        if (preg_match('/^([' . self::TOKEN_PREFIX . self::POINT_PREFIX . '])[A-Za-z0-9_-]{20,30}$/', $token, $m) === 1) {
            if ($m[1] === self::TOKEN_PREFIX) {
                $t = $this->repo->tableByTokenHash(hash('sha256', $token));
                if ($t !== null) {
                    $t += ['kind' => 'table', 'target_id' => (int) $t['table_id'], 'target_name' => (string) $t['table_name']];
                }
            } else {
                $t = $this->repo->pointByTokenHash(hash('sha256', $token));
                if ($t !== null) {
                    $t += ['kind' => 'point', 'target_id' => (int) $t['point_id'], 'target_name' => (string) $t['point_name'], 'qr_enabled' => 1, 'table_active' => $t['is_active']];
                }
            }
        }
        if ($t === null) {
            $this->limiter->hit('qr:bad:' . $ip, 20, 600, 900);
            throw new HttpException(404, 'not_found', 'Deze QR-code is niet (meer) geldig. Vraag de bediening om hulp.');
        }

        return $t;
    }

    /** Waarom er nu niet besteld kan worden, of null. @param array<string, mixed> $t */
    private function unavailableReason(array $t): ?string
    {
        $org = (int) $t['organization_id'];
        if (!(bool) $t['qr_ordering_enabled'] || !(bool) $t['qr_enabled'] || !(bool) $t['table_active'] || !$this->subscriptions->qrModuleActive($org)) {
            return self::UNAVAILABLE;
        }
        if ($t['kind'] === 'point' && $t['event_id'] !== null && ($this->club->activeEvent($org, (int) $t['location_id'])['id'] ?? null) !== (int) $t['event_id']) {
            return 'Bestellen via deze QR-code kan alleen tijdens ' . ($t['event_name'] ?? 'het evenement') . '. Bestel aan de toog.';
        }
        if ((bool) $t['qr_only_when_open'] && !$this->repo->hasOpenCashSession($org, (int) $t['location_id'])) {
            return 'De zaak is nu gesloten: bestellen via QR kan niet. Bestel aan de toog.';
        }

        return null;
    }

    /** Menu voor de gast: alleen wat op het QR-menu staat. @return array<string, mixed> */
    public function menu(string $token, string $ip): array
    {
        $t = $this->resolve($token, $ip);
        $org = (int) $t['organization_id'];
        $loc = (int) $t['location_id'];
        $reason = $this->unavailableReason($t);
        $out = [
            'organization' => (string) (($t['receipt_name'] ?? '') !== '' ? $t['receipt_name'] : $t['organization_name']),
            'table' => (string) $t['target_name'],
            'kind' => $t['kind'],
            'needs_name' => $t['kind'] === 'point',
            'pickup' => $t['kind'] === 'point' ? (string) $t['target_name'] : null,
            'available' => $reason === null,
            'message' => $reason,
            'max_items' => self::MAX_ITEMS,
            'max_amount_cents' => (int) $t['qr_max_amount_cents'],
            'requires_confirmation' => (bool) $t['qr_requires_confirmation'],
            'categories' => [],
            'products' => [],
            'bill' => null,
        ];
        if ($reason === self::UNAVAILABLE) {
            return $out; // module of tafel uit: geen menu tonen
        }
        $menu = $this->menuItems($org, $loc);
        $out['categories'] = $menu['categories'];
        $out['products'] = array_values($menu['products']);
        $out['allergens'] = $menu['allergens'];
        if ($t['kind'] === 'point') {
            return $out; // geen tafel, dus geen rekening van de tafel
        }
        $bill = $this->repo->tableBill($org, (int) $t['table_id']);
        $out['bill'] = [
            'lines' => array_map(static fn (array $l): array => ['name' => trim($l['product_name'] . ' ' . ($l['variant_name'] ?? '')), 'quantity' => (int) $l['quantity'], 'total_cents' => (int) $l['total_cents']], $bill),
            'total_cents' => array_sum(array_map(static fn (array $l): int => (int) $l['total_cents'], $bill)),
        ];

        return $out;
    }

    /**
     * Producten op het QR-menu: actief, aangevinkt, geen drankkaart of lidgeld, geen verplichte
     * keuze (extra's kiest de gast niet; een opmerking kan wel).
     *
     * @return array{categories: list<array<string, mixed>>, products: array<int, array<string, mixed>>, variants: array<int, array<string, mixed>>, allergens: mixed}
     */
    private function menuItems(int $org, int $loc): array
    {
        $c = $this->catalog->build($org, $loc);
        $required = [];
        foreach ($c['modifier_groups'] as $g) {
            if ((int) ($g['min_select'] ?? 0) > 0) {
                $required[(int) $g['id']] = true;
            }
        }
        $products = [];
        $variants = [];
        // Sprint 23: waarborgen (niet op het menu zelf; komen automatisch mee).
        $deposits = [];
        foreach ($c['products'] as $p) {
            if ($p['is_deposit'] ?? false) {
                foreach ($p['variants'] as $v) {
                    $deposits[(int) $v['id']] = ['product_name' => $p['name'], 'variant_name' => $v['name'], 'price_cents' => (int) $v['price_cents'], 'available' => (bool) $v['is_available']];
                }
            }
        }
        foreach ($c['products'] as $p) {
            if (($p['is_deposit'] ?? false) || !($p['on_qr_menu'] ?? true) || $p['is_token_card'] || ($p['is_membership'] ?? false)
                || array_filter($p['modifier_group_ids'], static fn (int $id): bool => isset($required[$id])) !== []) {
                continue;
            }
            $vs = [];
            foreach ($p['variants'] as $v) {
                $deposit = ($v['deposit'] ?? null) !== null && isset($deposits[$v['deposit']['variant_id']]) ? $v['deposit'] : null;
                $vs[] = ['id' => $v['id'], 'name' => $v['name'], 'price_cents' => $v['price_cents'], 'available' => (bool) $v['is_available']]
                    + ($deposit !== null ? ['deposit_cents' => $deposits[$deposit['variant_id']]['price_cents'] * $deposit['quantity'], 'deposit_name' => $deposits[$deposit['variant_id']]['product_name']] : []);
                $variants[(int) $v['id']] = ['product_name' => $p['name'], 'variant_name' => $v['name'], 'price_cents' => (int) $v['price_cents'], 'available' => (bool) $v['is_available'], 'deposit' => $deposit];
            }
            $products[(int) $p['id']] = ['id' => $p['id'], 'category_id' => $p['category_id'], 'name' => $p['name'], 'description' => $p['description'] ?? null,
                'allergens' => $p['allergens'], 'variants' => $vs];
        }
        $used = array_unique(array_column($products, 'category_id'));
        $categories = array_values(array_filter($c['categories'], static fn (array $cat): bool => in_array($cat['id'], $used, true)));

        return ['categories' => array_map(static fn (array $cat): array => ['id' => $cat['id'], 'name' => $cat['name']], $categories), 'products' => $products, 'variants' => $variants, 'allergens' => $c['allergens'], 'deposits' => $deposits];
    }

    /**
     * Een QR-bestelling plaatsen.
     *
     * @param array<string, mixed> $data lines: [{variant_id, quantity, note}], note
     * @return array<string, mixed>
     */
    public function place(string $token, array $data, string $ip): array
    {
        $t = $this->resolve($token, $ip);
        if (($reason = $this->unavailableReason($t)) !== null) {
            throw HttpException::conflict('unavailable', $reason);
        }
        if (trim((string) ($data['website'] ?? '')) !== '') {
            throw HttpException::conflict('unavailable', self::UNAVAILABLE); // honeypot
        }
        $org = (int) $t['organization_id'];
        $isPoint = $t['kind'] === 'point';
        $isDemo = DemoService::isDemo($this->db, $org);
        // Tafel: één bestelling per halve minuut per tafel. Punt of demo (veel gasten, één code): per toestel.
        $throttle = $isPoint || $isDemo ? 'qr:' . $t['kind'] . ':' . $t['target_id'] . ':' . $ip : 'qr:table:' . $t['target_id'];
        if ($this->limiter->lockedFor($throttle) > 0) {
            throw new HttpException(429, 'too_fast', $isPoint ? 'Je bestelde net. Wacht een halve minuut en probeer opnieuw.' : 'Aan deze tafel werd net besteld. Wacht een halve minuut en probeer opnieuw.');
        }
        // Sprint 18 (B2): 10 per uur per tafel (of punt) en IP-adres; 60 per uur per IP-adres. Gasten
        // op de wifi van het café delen één IP-adres; met 10 per IP-adres was na tien bestellingen alles dicht.
        $perTarget = 'qr:target:' . $t['kind'] . ':' . $t['target_id'] . ':' . $ip;
        if ($this->limiter->lockedFor($perTarget) > 0 || $this->limiter->lockedFor('qr:ip:' . $ip) > 0) {
            throw new HttpException(429, 'too_many_requests', 'Te veel bestellingen na elkaar. Bestel even aan de toog.');
        }
        $in = new Input($data);
        $raw = $in->list('lines', true, self::MAX_ITEMS) ?? [];
        $note = $in->string('note', false, 200);
        $guestName = $in->string('guest_name', $isPoint, 30);
        $in->validate();
        $guestName = $guestName !== null && trim($guestName) !== '' ? trim($guestName) : null;
        if ($isPoint && $guestName === null) {
            throw ValidationException::field('guest_name', 'Geef je voornaam: zo roepen we je af als je bestelling klaar is.');
        }
        $items = $this->menuItems($org, (int) $t['location_id']);
        $menu = $items['variants'];
        $depositQty = [];
        $lines = [];
        $errors = [];
        foreach ($raw as $i => $r) {
            $li = new Input(is_array($r) ? $r : []);
            $variantId = $li->int('variant_id', true, 1);
            $qty = $li->int('quantity', true, 1, self::MAX_ITEMS);
            $lineNote = $li->string('note', false, 120);
            try {
                $li->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors["lines.$i.$f"] = $m;
                }
                continue;
            }
            $v = $menu[(int) $variantId] ?? null;
            if ($v === null) {
                $errors["lines.$i.variant_id"] = 'Dit product staat niet (meer) op het menu.';
                continue;
            }
            if (!$v['available']) {
                $errors["lines.$i.variant_id"] = 'Uitverkocht: ' . $v['product_name'] . '.';
                continue;
            }
            $lines[] = ['variant_id' => (int) $variantId, 'product_name' => $v['product_name'], 'variant_name' => $v['variant_name'],
                'quantity' => (int) $qty, 'unit_price_cents' => $v['price_cents'], 'note' => $lineNote !== null && trim($lineNote) !== '' ? trim($lineNote) : null];
            if ($v['deposit'] !== null) {
                $depositQty[$v['deposit']['variant_id']] = ($depositQty[$v['deposit']['variant_id']] ?? 0) + $qty * $v['deposit']['quantity'];
            }
        }
        // Sprint 23: de waarborg (bv. bekers) komt automatisch mee op de bestelling.
        foreach ($depositQty as $depositId => $qty) {
            $d = $items['deposits'][$depositId];
            if (!$d['available']) {
                continue;
            }
            $lines[] = ['variant_id' => (int) $depositId, 'product_name' => $d['product_name'], 'variant_name' => $d['variant_name'],
                'quantity' => min($qty, 999), 'unit_price_cents' => $d['price_cents'], 'note' => null];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($lines === []) {
            throw ValidationException::field('lines', 'Kies minstens één product.');
        }
        if (array_sum(array_column($lines, 'quantity')) - array_sum($depositQty) > self::MAX_ITEMS) {
            throw ValidationException::field('lines', 'Maximaal ' . self::MAX_ITEMS . ' stuks per bestelling. Bestel de rest apart of aan de toog.');
        }
        $total = array_sum(array_map(static fn (array $l): int => $l['quantity'] * $l['unit_price_cents'], $lines));
        if ($total > (int) $t['qr_max_amount_cents']) {
            throw ValidationException::field('lines', 'Deze bestelling is te groot voor QR (max. € ' . number_format((int) $t['qr_max_amount_cents'] / 100, 2, ',', '.') . '). Bestel aan de toog.');
        }

        $publicId = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $id = $this->db->transaction(fn (): int => $this->repo->insertGuestOrder([
            'public_id' => $publicId, 'organization_id' => $org, 'location_id' => (int) $t['location_id'],
            'table_id' => $isPoint ? null : $t['target_id'], 'point_id' => $isPoint ? $t['target_id'] : null, 'guest_name' => $isPoint ? $guestName : null,
            'note' => $note !== null && trim($note) !== '' ? trim($note) : null, 'total_cents' => $total,
            'ip_prefix' => self::ipPrefix($ip), 'created_at' => SystemClock::toDb($this->clock->now()),
        ], $lines));
        if ($isDemo) {
            // Sprint 15: demo van de startpagina: meteen bevestigd, geen echte bestelling.
            $this->db->query("UPDATE POS_guest_orders SET status = 'accepted', handled_at = created_at WHERE organization_id = ? AND id = ?", [$org, $id]);
        }
        $this->limiter->hit($throttle, 1, 30, 30);
        $this->limiter->hit($perTarget, self::MAX_PER_TARGET_HOUR, 3600, 3600);
        $this->limiter->hit('qr:ip:' . $ip, self::MAX_PER_IP_HOUR, 3600, 3600);
        $this->audit->record($org, 'qr.order_placed', (int) $t['location_id'], null, null, 'guest_order', $id, [$isPoint ? 'point' : 'table' => $t['target_id'], 'total_cents' => $total]);

        return $this->guestView($org, (array) $this->repo->guestOrderByPublicId($org, $t['kind'], (int) $t['target_id'], $publicId));
    }

    /** Status van een QR-bestelling voor de gast. @return array<string, mixed> */
    public function status(string $token, string $publicId, string $ip): array
    {
        $t = $this->resolve($token, $ip);
        $org = (int) $t['organization_id'];
        $this->repo->expire($org, (int) $t['location_id'], $this->expireBefore(), SystemClock::toDb($this->clock->now()));
        $g = preg_match('/^[A-Za-z0-9_-]{22}$/', $publicId) === 1 ? $this->repo->guestOrderByPublicId($org, $t['kind'], (int) $t['target_id'], $publicId) : null;
        if ($g === null) {
            throw HttpException::notFound();
        }

        return $this->guestView($org, $g);
    }

    /** @param array<string, mixed> $g @return array<string, mixed> */
    private function guestView(int $org, array $g): array
    {
        $status = (string) $g['status'];
        $demo = $status === 'accepted' && $g['order_id'] === null && $g['handled_by_user_id'] === null && DemoService::isDemo($this->db, $org);
        if ($status === 'accepted' && $g['batch_id'] !== null && $this->repo->batchReady($org, (int) $g['batch_id'])) {
            $status = 'ready';
        } elseif ($demo && strtotime($g['created_at'] . ' UTC') + DemoService::READY_AFTER_SECONDS <= $this->clock->now()->getTimestamp()) {
            $status = 'ready'; // demo: "klaar" na 20 seconden
        }

        return [
            'id' => (string) $g['public_id'],
            'status' => $status,
            'reason' => $g['reject_reason'],
            // Sprint 15: bestelnummer om af te halen (QR-punt).
            'number' => $g['point_id'] !== null && isset($g['order_number']) ? (int) $g['order_number'] : null,
            'demo' => $demo,
            'guest_name' => $g['guest_name'] ?? null,
            'total_cents' => (int) $g['total_cents'],
            'created_at' => $g['created_at'],
            'lines' => array_map(static fn (array $l): array => ['name' => trim($l['product_name'] . ' ' . ($l['variant_name'] ?? '')), 'quantity' => (int) $l['quantity'],
                'unit_price_cents' => (int) $l['unit_price_cents'], 'note' => $l['note']], $this->repo->lines($org, (int) $g['id'])),
        ];
    }

    // ---------------------------------------------------------------- kassa

    /**
     * QR-bestellingen voor de kassa (wachtend en het laatste kwartier). Zonder verplichte
     * bevestiging aanvaardt deze kassa de wachtende bestellingen meteen.
     *
     * @return array<string, mixed>
     */
    public function forPos(array $device, array $staff): array
    {
        $org = $device['organization_id'];
        $loc = $device['location_id'];
        $settings = $this->repo->settings($org, $loc) ?? ['enabled' => false, 'requires_confirmation' => true];
        $enabled = $settings['enabled'] && $this->subscriptions->qrModuleActive($org);
        $now = SystemClock::toDb($this->clock->now());
        $this->repo->expire($org, $loc, $this->expireBefore(), $now);
        $auto = [];
        if ($enabled && !$settings['requires_confirmation'] && in_array(Permission::ORDERS_CREATE, $staff['permissions'], true)) {
            foreach ($this->repo->forPos($org, $loc, $now) as $g) {
                if ($g['status'] !== 'pending') {
                    continue;
                }
                try {
                    $this->accept($device, $staff, (int) $g['id'], []);
                    $auto[] = (int) $g['id'];
                } catch (HttpException|ValidationException) {
                    // blijft wachten; het personeel ziet de melding en beslist
                }
            }
        }
        $since = SystemClock::toDb($this->clock->now()->modify('-15 minutes'));
        $list = $this->repo->forPos($org, $loc, $since);

        return [
            'enabled' => $enabled,
            'requires_confirmation' => $settings['requires_confirmation'],
            'pending' => count(array_filter($list, static fn (array $g): bool => $g['status'] === 'pending')),
            'auto_accepted' => $auto,
            'orders' => array_map(fn (array $g): array => [
                'id' => (int) $g['id'],
                'table' => $g['table_id'] !== null ? ['id' => (int) $g['table_id'], 'name' => $g['table_name'], 'open_parts' => $this->orderRepo->openParts($org, (int) $g['table_id'])] : null,
                'point' => $g['point_id'] !== null ? ['id' => (int) $g['point_id'], 'name' => $g['point_name']] : null,
                'guest_name' => $g['guest_name'],
                'status' => $g['status'],
                'reason' => $g['reject_reason'],
                'note' => $g['note'],
                'total_cents' => (int) $g['total_cents'],
                'created_at' => $g['created_at'],
                'handled_at' => $g['handled_at'],
                'handled_by' => $g['handled_by'],
                'lines' => array_map(static fn (array $l): array => ['variant_id' => (int) $l['variant_id'], 'name' => trim($l['product_name'] . ' ' . ($l['variant_name'] ?? '')),
                    'quantity' => (int) $l['quantity'], 'unit_price_cents' => (int) $l['unit_price_cents'], 'note' => $l['note']], $this->repo->lines($org, (int) $g['id'])),
            ], $list),
        ];
    }

    /** Alleen het aantal wachtende (lichte vraag voor de kassa). */
    public function pendingCount(array $device): int
    {
        return $this->repo->countPending($device['organization_id'], $device['location_id']);
    }

    /**
     * Aanvaarden: de regels komen op de open rekening van de tafel (of het gekozen deel; anders een
     * nieuwe) en gaan naar keuken en bar zoals een gewone bestelling.
     *
     * @param array<string, mixed> $data table_part (verplicht bij een gesplitste tafel)
     * @return array<string, mixed> de bestelling
     */
    public function accept(array $device, array $staff, int $id, array $data): array
    {
        if (!in_array(Permission::ORDERS_CREATE, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht om te bestellen op dit toestel.');
        }
        $org = $device['organization_id'];
        $in = new Input($data);
        $part = $in->oneOf('table_part', OrderService::PARTS, false);
        $in->validate();

        return $this->db->transaction(function () use ($device, $staff, $org, $id, $part): array {
            $g = $this->repo->guestOrder($org, $id, true);
            if ($g === null || (int) $g['location_id'] !== $device['location_id']) {
                throw HttpException::notFound();
            }
            if ($g['status'] !== 'pending') {
                throw HttpException::conflict('already_handled', 'Deze QR-bestelling werd al behandeld.');
            }
            if ($g['created_at'] < $this->expireBefore()) {
                throw HttpException::conflict('expired', 'Deze QR-bestelling is vervallen (niet bevestigd binnen ' . self::EXPIRE_MINUTES . ' minuten).');
            }
            if ($g['point_id'] !== null) {
                return $this->acceptAtPoint($device, $staff, $g);
            }
            $tableId = (int) $g['table_id'];
            $parts = $this->orderRepo->openParts($org, $tableId);
            if ($part === null) {
                if (count($parts) > 1) {
                    throw HttpException::conflict('choose_part', 'Deze tafel is gesplitst: kies de rekening (' . implode(', ', $parts) . ').');
                }
                $part = $parts[0] ?? 'A';
            }
            $open = $this->db->query("SELECT uuid FROM POS_orders WHERE organization_id = ? AND table_id = ? AND table_part = ? AND status = 'open'", [$org, $tableId, $part])->fetchColumn();
            $uuid = $open !== false ? Uuid::toString((string) $open) : Uuid::v7();
            $batch = Uuid::v7();
            $lines = array_map(static fn (array $l): array => ['variant_id' => (int) $l['variant_id'], 'quantity' => (int) $l['quantity']]
                + ($l['note'] !== null ? ['note' => (string) $l['note']] : []), $this->repo->lines($org, $id));
            $view = $this->orders->send($device, $staff, $uuid, [
                'batch_uuid' => $batch,
                'order' => ['order_type' => 'table', 'table_id' => $tableId, 'table_part' => $part] + ($g['note'] !== null && $open === false ? ['note' => (string) $g['note']] : []),
                'lines' => $lines,
            ]);
            $order = $this->orderRepo->findOrderByUuid($org, Uuid::toBinary($view['uuid']));
            $batchRow = $this->orderRepo->findBatchByUuid(Uuid::toBinary($batch));
            $this->repo->markHandled($org, $id, 'accepted', null, $order['id'] ?? null, $batchRow['id'] ?? null, $staff['id'], $device['id'], SystemClock::toDb($this->clock->now()));
            $this->audit->record($org, 'qr.order_accepted', $device['location_id'], $staff['id'], $device['id'], 'guest_order', $id, ['order' => $view['number'], 'table' => $tableId, 'part' => $part]);

            return $view;
        });
    }

    /**
     * Sprint 15: QR-punt: een nieuwe toogbestelling met de naam van de gast (afhalen aan de toog).
     *
     * @param array<string, mixed> $g
     * @return array<string, mixed>
     */
    private function acceptAtPoint(array $device, array $staff, array $g): array
    {
        $org = $device['organization_id'];
        $id = (int) $g['id'];
        $batch = Uuid::v7();
        $lines = array_map(static fn (array $l): array => ['variant_id' => (int) $l['variant_id'], 'quantity' => (int) $l['quantity']]
            + ($l['note'] !== null ? ['note' => (string) $l['note']] : []), $this->repo->lines($org, $id));
        $view = $this->orders->send($device, $staff, Uuid::v7(), [
            'batch_uuid' => $batch,
            'order' => ['order_type' => 'counter', 'label' => (string) $g['guest_name']] + ($g['note'] !== null ? ['note' => (string) $g['note']] : []),
            'lines' => $lines,
        ]);
        $order = $this->orderRepo->findOrderByUuid($org, Uuid::toBinary($view['uuid']));
        $batchRow = $this->orderRepo->findBatchByUuid(Uuid::toBinary($batch));
        $this->repo->markHandled($org, $id, 'accepted', null, $order['id'] ?? null, $batchRow['id'] ?? null, $staff['id'], $device['id'], SystemClock::toDb($this->clock->now()));
        $this->audit->record($org, 'qr.order_accepted', $device['location_id'], $staff['id'], $device['id'], 'guest_order', $id, ['order' => $view['number'], 'point' => (int) $g['point_id']]);

        return $view;
    }

    /** @param array<string, mixed> $data reason */
    public function reject(array $device, array $staff, int $id, array $data): void
    {
        if (!in_array(Permission::ORDERS_CREATE, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht om te bestellen op dit toestel.');
        }
        $in = new Input($data);
        $reason = $in->string('reason', true, 120, 2);
        $in->validate();
        $org = $device['organization_id'];
        $this->db->transaction(function () use ($device, $staff, $org, $id, $reason): void {
            $g = $this->repo->guestOrder($org, $id, true);
            if ($g === null || (int) $g['location_id'] !== $device['location_id']) {
                throw HttpException::notFound();
            }
            if ($g['status'] !== 'pending') {
                throw HttpException::conflict('already_handled', 'Deze QR-bestelling werd al behandeld.');
            }
            $this->repo->markHandled($org, $id, 'rejected', (string) $reason, null, null, $staff['id'], $device['id'], SystemClock::toDb($this->clock->now()));
            $this->audit->record($org, 'qr.order_rejected', $device['location_id'], $staff['id'], $device['id'], 'guest_order', $id, ['reason' => $reason]);
        });
    }

    // ---------------------------------------------------------------- beheer

    /** @return array<string, mixed> */
    public function admin(AuthContext $ctx, int $locationId): array
    {
        $this->authz->require($ctx, Permission::FLOOR_MANAGE, $locationId);
        $org = $ctx->organizationId;
        $settings = $this->repo->settings($org, $locationId);
        if ($settings === null) {
            throw HttpException::notFound();
        }

        return [
            'module' => $this->subscriptions->qrModuleView($org),
            'settings' => $settings,
            'tables' => array_map(static fn (array $t): array => ['id' => (int) $t['id'], 'name' => $t['name'], 'area' => $t['area_name'],
                'qr_enabled' => (bool) $t['qr_enabled'], 'has_code' => $t['qr_token_encrypted'] !== null, 'active' => (bool) $t['active']], $this->repo->tables($org, $locationId)),
            'points' => array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'name' => $p['name'], 'active' => (bool) $p['is_active'],
                'event_id' => $p['event_id'] !== null ? (int) $p['event_id'] : null, 'event_name' => $p['event_name'], 'has_code' => $p['qr_token_encrypted'] !== null], $this->repo->points($org, $locationId)),
            'events' => $this->repo->events($org),
        ];
    }

    /**
     * Sprint 15: QR-punt aanmaken of wijzigen (naam, evenement, aan/uit).
     *
     * @param array<string, mixed> $data
     */
    public function savePoint(AuthContext $ctx, int $locationId, ?int $id, array $data): int
    {
        $org = $ctx->organizationId;
        if ($id !== null) {
            $p = $this->repo->point($org, $id);
            if ($p === null) {
                throw HttpException::notFound();
            }
            $locationId = (int) $p['location_id'];
        }
        $this->authz->require($ctx, Permission::FLOOR_MANAGE, $locationId);
        if ($this->repo->settings($org, $locationId) === null) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $name = trim((string) $in->string('name', true, 40, 1));
        $eventId = $in->int('event_id', false, 1);
        $active = array_key_exists('active', $data) ? $data['active'] === true : true;
        $in->validate();
        if ($eventId !== null && !$this->repo->eventExists($org, $eventId)) {
            throw ValidationException::field('event_id', 'Onbekend evenement.');
        }
        try {
            if ($id === null) {
                $id = $this->repo->insertPoint($org, $locationId, $name, $eventId);
                $this->issuePointCode($org, $id);
            } else {
                $this->repo->updatePoint($org, $id, $name, $eventId, $active);
            }
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                throw ValidationException::field('name', 'Er is al een QR-punt met die naam.');
            }
            throw $e;
        }
        $this->audit->record($org, 'qr.point_saved', $locationId, $ctx->userId, null, 'qr_point', $id, ['name' => $name, 'event_id' => $eventId, 'active' => $active]);

        return $id;
    }

    public function newPointCode(AuthContext $ctx, int $id): void
    {
        $p = $this->repo->point($ctx->organizationId, $id);
        if ($p === null) {
            throw HttpException::notFound();
        }
        $this->authz->require($ctx, Permission::FLOOR_MANAGE, (int) $p['location_id']);
        $this->issuePointCode($ctx->organizationId, $id);
        $this->audit->record($ctx->organizationId, 'qr.code_replaced', (int) $p['location_id'], $ctx->userId, null, 'qr_point', $id);
    }

    private function issuePointCode(int $org, int $id): string
    {
        $code = self::POINT_PREFIX . rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $this->repo->setPointToken($org, $id, hash('sha256', $code), base64_encode($this->secrets->encrypt($code, self::TOKEN_PURPOSE)));

        return $code;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function saveSettings(AuthContext $ctx, int $locationId, array $data): array
    {
        $this->authz->require($ctx, Permission::FLOOR_MANAGE, $locationId);
        $org = $ctx->organizationId;
        $current = $this->repo->settings($org, $locationId);
        if ($current === null) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $max = $in->int('max_amount_cents', false, 100, 100000);
        $new = $current;
        foreach (['enabled', 'requires_confirmation', 'only_when_open'] as $k) {
            if (array_key_exists($k, $data)) {
                if (!is_bool($data[$k])) {
                    $in->addError($k, 'Moet true of false zijn.');
                    continue;
                }
                $new[$k] = $data[$k];
            }
        }
        $in->validate();
        if ($max !== null) {
            $new['max_amount_cents'] = $max;
        }
        if ($new['enabled'] && !$current['enabled'] && !$this->subscriptions->qrModuleActive($org)) {
            throw HttpException::conflict('module_inactive', 'De module QR-bestellen zit niet in je abonnement. Neem ze in Beheer → Instellingen → Abonnement.');
        }
        $countsBefore = $this->subscriptions->locationCounts($org);
        $this->repo->saveSettings($org, $locationId, $new);
        // Sprint 17: de QR-module wordt per vestiging aangerekend.
        if ($new['enabled'] !== $current['enabled']) {
            $this->subscriptions->priceChanged($org, $ctx->userId, 'QR-bestellen ' . ($new['enabled'] ? 'aan' : 'uit') . ' in een vestiging', $countsBefore);
        }
        $this->audit->record($org, 'qr.settings_changed', $locationId, $ctx->userId, null, 'location', $locationId, ['before' => $current, 'after' => $new]);

        return $new;
    }

    public function setTableEnabled(AuthContext $ctx, int $tableId, bool $on): void
    {
        $t = $this->tableFor($ctx, $tableId);
        $this->repo->setTableEnabled($ctx->organizationId, $tableId, $on);
        $this->audit->record($ctx->organizationId, 'qr.table_' . ($on ? 'enabled' : 'disabled'), (int) $t['location_id'], $ctx->userId, null, 'table', $tableId);
    }

    /** Nieuwe code voor een tafel: de oude QR-code werkt niet meer. */
    public function newCode(AuthContext $ctx, int $tableId): void
    {
        $t = $this->tableFor($ctx, $tableId);
        $this->issueCode($ctx->organizationId, $tableId);
        $this->audit->record($ctx->organizationId, 'qr.code_replaced', (int) $t['location_id'], $ctx->userId, null, 'table', $tableId);
    }

    /** Nieuwe codes voor alle tafels van een vestiging. */
    public function newCodes(AuthContext $ctx, int $locationId): int
    {
        $this->authz->require($ctx, Permission::FLOOR_MANAGE, $locationId);
        $n = 0;
        foreach ($this->repo->tables($ctx->organizationId, $locationId) as $t) {
            $this->issueCode($ctx->organizationId, (int) $t['id']);
            $n++;
        }
        foreach ($this->repo->points($ctx->organizationId, $locationId) as $p) {
            $this->issuePointCode($ctx->organizationId, (int) $p['id']);
            $n++;
        }
        $this->audit->record($ctx->organizationId, 'qr.codes_replaced', $locationId, $ctx->userId, null, 'location', $locationId, ['tables' => $n]);

        return $n;
    }

    /**
     * Kaartjes om af te drukken: per tafel de link en de QR-code (maakt een code voor wie er nog
     * geen heeft). POST, want het kan codes aanmaken.
     *
     * @return array<string, mixed>
     */
    public function cards(AuthContext $ctx, int $locationId): array
    {
        $this->authz->require($ctx, Permission::FLOOR_MANAGE, $locationId);
        $org = $ctx->organizationId;
        $cards = [];
        foreach ($this->repo->tables($org, $locationId) as $t) {
            if (!(bool) $t['active'] || !(bool) $t['qr_enabled']) {
                continue;
            }
            $code = $t['qr_token_encrypted'] !== null
                ? $this->secrets->decrypt((string) base64_decode((string) $t['qr_token_encrypted'], true), self::TOKEN_PURPOSE)
                : $this->issueCode($org, (int) $t['id']);
            $url = $this->links->link('/t/' . $code);
            $cards[] = ['kind' => 'table', 'table' => $t['name'], 'area' => $t['area_name'], 'url' => $url, 'qr' => $this->qrImage($url)];
        }
        // Sprint 15: QR-punten zonder tafel (als affiche).
        foreach ($this->repo->points($org, $locationId) as $p) {
            if (!(bool) $p['is_active']) {
                continue;
            }
            $code = $p['qr_token_encrypted'] !== null
                ? $this->secrets->decrypt((string) base64_decode((string) $p['qr_token_encrypted'], true), self::TOKEN_PURPOSE)
                : $this->issuePointCode($org, (int) $p['id']);
            $url = $this->links->link('/t/' . $code);
            $cards[] = ['kind' => 'point', 'table' => $p['name'], 'area' => $p['event_name'], 'url' => $url, 'qr' => $this->qrImage($url)];
        }
        $name = $this->db->query('SELECT COALESCE(NULLIF(receipt_name, \'\'), name) FROM POS_organizations WHERE id = ?', [$org])->fetchColumn();

        return ['organization' => (string) $name, 'cards' => $cards, 'secure' => str_starts_with($this->links->link('/'), 'https://')];
    }

    private function qrImage(string $url): string
    {
        return (new \chillerlan\QRCode\QRCode(new \chillerlan\QRCode\QROptions(['outputBase64' => true, 'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M])))->render($url);
    }

    private function issueCode(int $org, int $tableId): string
    {
        $code = self::TOKEN_PREFIX . rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $this->repo->setToken($org, $tableId, hash('sha256', $code), base64_encode($this->secrets->encrypt($code, self::TOKEN_PURPOSE)));

        return $code;
    }

    /** @return array<string, mixed> */
    private function tableFor(AuthContext $ctx, int $tableId): array
    {
        $t = $this->repo->table($ctx->organizationId, $tableId);
        if ($t === null) {
            throw HttpException::notFound();
        }
        $this->authz->require($ctx, Permission::FLOOR_MANAGE, (int) $t['location_id']);

        return $t;
    }

    private function expireBefore(): string
    {
        return SystemClock::toDb($this->clock->now()->modify('-' . self::EXPIRE_MINUTES . ' minutes'));
    }

    /** IPv4 → a.b.c.0, IPv6 → de eerste 4 groepen (privacy: niet het volledige adres bewaren). */
    public static function ipPrefix(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return preg_replace('/\.\d+$/', '.0', $ip);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $bin = (string) inet_pton($ip);

            return (string) inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8));
        }

        return null;
    }
}
