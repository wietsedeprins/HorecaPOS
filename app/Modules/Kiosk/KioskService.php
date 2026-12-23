<?php

declare(strict_types=1);

namespace App\Modules\Kiosk;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Core\Logging\Logger;
use App\Core\Uuid;
use App\Modules\Access\Permission;
use App\Modules\Billing\SubscriptionService;
use App\Modules\Catalog\DeviceCatalog;
use App\Modules\Catalog\ProductImages;
use App\Modules\Orders\OrderService;
use App\Modules\Payments\CheckoutService;
use App\Modules\Printing\PrintService;
use App\Modules\Terminals\TerminalService;

/**
 * Sprint 25: de kiosk (zelf bestellen en betalen).
 *
 * Volgorde: (1) de kiosk stuurt het mandje, de server rekent de prijs en start de betaling op de
 * terminal van de kiosk; (2) pas als de betaling geslaagd is, gaat de bestelling naar keuken en
 * bar en komt het ticket ("eerst betaald, dan pas naar de keuken"); (3) de klant krijgt een bon
 * met het afhaalnummer. Stap 2 is idempotent (vaste UUID's afgeleid van de kioskbestelling) en
 * loopt ook vanuit cron, voor het geval de kiosk wegvalt net na het betalen.
 *
 * Nooit op de kiosk: producten met alcohol (geen leeftijdscontrole), waarborgen als los product,
 * drankkaarten en lidgeld. Terugbetalen gebeurt alleen aan de kassa.
 */
final class KioskService
{
    public const MAX_LINES = 40;
    /** Hoe lang een betaling mag lopen voordat cron ze opgeeft (de terminal zelf stopt eerder). */
    private const PAYING_TIMEOUT = 900;
    private const MAX_ATTEMPTS = 10;

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
        private OrderService $orders,
        private CheckoutService $checkout,
        private TerminalService $terminals,
        private PrintService $printing,
        private DeviceCatalog $catalog,
        private ProductImages $images,
        private SubscriptionService $subscriptions,
        private \App\Modules\Catalog\MenuService $menus,
        private \App\Modules\Catalog\TranslationService $translations,
        private ?Logger $logger = null,
    ) {
    }

    // ---------------------------------------------------------------- toestand en kaart

    /**
     * Open of gesloten, met de reden (die toont de kiosk) en de kaart.
     *
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    public function state(array $device): array
    {
        $this->requireKiosk($device);
        $org = $device['organization_id'];
        $closed = $this->closedReason($device);
        $location = $this->db->query('SELECT l.name, o.name AS org_name FROM POS_locations l JOIN POS_organizations o ON o.id = l.organization_id WHERE l.organization_id = ? AND l.id = ?',
            [$org, $device['location_id']])->fetch();

        return [
            'open' => $closed === null,
            'closed_reason' => $closed,
            'name' => $device['name'],
            'organization' => $location['org_name'] ?? '',
            'location' => $location['name'] ?? '',
            'max_cents' => (int) $device['kiosk_max_cents'],
            'terminal' => $this->terminals->deviceInfo($device)['terminal'],
            // Sprint 26: betaalwijzen (kaart op de terminal, QR-code) en de taal waarmee de kiosk begint.
            'payment_methods' => $this->methods($device),
            'language' => (string) ($device['kiosk_language'] ?? 'nl'),
            // Sprint 26: bonprinter (ok, none = geen bonprinter, error = bv. zonder papier): dan zegt de kiosk "onthoud je nummer".
            'receipt' => $this->receiptState($device),
            'catalog' => $closed === null || $closed === 'closed' ? $this->menu($org, $device['location_id']) : null,
        ];
    }

    /** null = open; anders de reden (closed, no_terminal, subscription, day_closed). @param array<string, mixed> $device */
    private function closedReason(array $device): ?string
    {
        $org = $device['organization_id'];
        if (!$this->subscriptions->kioskActive($org)) {
            return 'subscription';
        }
        if ((bool) $device['kiosk_closed']) {
            return 'closed';
        }
        if ($this->methods($device) === []) {
            return 'no_terminal'; // geen terminal en geen QR: niet betalen = niet bestellen
        }
        $day = $this->db->query("SELECT 1 FROM POS_z_reports z JOIN POS_locations l ON l.organization_id = z.organization_id AND l.id = z.location_id
                                  WHERE z.organization_id = ? AND z.location_id = ? AND z.business_date = ?", [$org, $device['location_id'], $this->businessDate($device)])->fetchColumn();

        return $day !== false ? 'day_closed' : null;
    }

    /**
     * Sprint 26: hoe kan de klant hier betalen? Kaart als er een terminal aan de kiosk hangt, QR als
     * Mollie (of de oefenterminal) ingesteld is; telkens alleen als de kiosk die betaalwijze toont.
     *
     * @param array<string, mixed> $device
     * @return list<string>
     */
    private function methods(array $device): array
    {
        $pay = (string) ($device['kiosk_pay'] ?? 'both');
        $out = [];
        if ($pay !== 'qr' && $this->terminals->deviceInfo($device)['terminal'] !== null) {
            $out[] = 'card';
        }
        if ($pay !== 'card' && $this->terminals->qrAvailable($device['organization_id'])) {
            $out[] = 'qr';
        }

        return $out;
    }

    /** @return array<string, mixed> alleen wat op de kiosk mag */
    private function menu(int $org, int $locationId): array
    {
        $full = $this->catalog->build($org, $locationId);
        $images = $this->images->versions($org);
        $deposits = [];
        foreach ($full['products'] as $p) {
            if ($p['is_deposit']) {
                foreach ($p['variants'] as $v) {
                    $deposits[$v['id']] = ['name' => $p['name'] . ($v['name'] !== null ? ' ' . $v['name'] : ''), 'price_cents' => $v['price_cents']];
                }
            }
        }
        $products = [];
        foreach ($full['products'] as $p) {
            if (self::allowed($p)) {
                $products[] = self::kioskProduct($p, $images);
            }
        }
        // Sprint 26: menu's op de kiosk. Een onderdeel hoeft zelf niet "op de kiosk" te staan, maar
        // alcohol, waarborgen, drankkaarten en lidgeld nooit (ook niet als onderdeel van een menu).
        $byId = [];
        foreach ($full['products'] as $p) {
            $byId[$p['id']] = $p;
        }
        $extra = [];
        $menus = [];
        foreach ($full['menus'] as $m) {
            if (!$m['on_kiosk'] || !self::menuAllowed($m, $byId)) {
                continue;
            }
            foreach ($m['slots'] as $s) {
                foreach ($s['options'] as $o) {
                    $extra[$o['product_id']] = true;
                }
            }
            $menus[] = $m;
        }
        $listed = array_column($products, 'id');
        $parts = [];
        foreach (array_keys($extra) as $pid) {
            if (!in_array($pid, $listed, true)) {
                $parts[] = self::kioskProduct($byId[$pid], $images) + ['menu_only' => true];
            }
        }
        $used = array_unique(array_merge(array_column($products, 'category_id'), array_column($menus, 'category_id')));
        $all = array_merge($products, $parts);
        $groupIds = array_unique(array_merge([], ...array_column($all, 'modifier_group_ids')));
        // Suggesties ("iets erbij?"): alleen producten die zelf op de kiosk staan.
        $suggestions = [];
        foreach ($this->menus->suggestions($org) as $pid => $ids) {
            $ok = array_values(array_intersect($ids, $listed));
            if ($ok !== [] && in_array($pid, $listed, true)) {
                $suggestions[$pid] = $ok;
            }
        }

        return [
            'version' => $full['version'],
            'categories' => array_values(array_filter($full['categories'], static fn (array $c): bool => in_array($c['id'], $used, true))),
            'products' => $all,
            'menus' => $menus,
            'suggestions' => (object) $suggestions,
            'modifier_groups' => array_values(array_filter($full['modifier_groups'], static fn (array $g): bool => in_array($g['id'], $groupIds, true))),
            'deposits' => (object) $deposits,
            'allergens' => $full['allergens'],
            // Sprint 26: Frans en Engels (zonder vertaling: Nederlands).
            'translations' => (object) $this->translations->all($org),
        ];
    }

    /** @param array<string, mixed> $device */
    private function receiptState(array $device): string
    {
        $printer = $this->printing->devicePrinter($device, false);
        if ($printer === null) {
            return 'none';
        }

        return $printer['last_status'] === 'error' ? 'error' : 'ok';
    }

    /** @param array<string, mixed> $p @param array<int, string> $images @return array<string, mixed> */
    private static function kioskProduct(array $p, array $images): array
    {
        return [
            'id' => $p['id'], 'category_id' => $p['category_id'], 'name' => $p['name'], 'description' => $p['description'], 'color' => $p['color'],
            'image_version' => $images[$p['id']] ?? null, 'allergens' => $p['allergens'], 'modifier_group_ids' => $p['modifier_group_ids'],
            'variants' => array_map(static fn (array $v): array => [
                'id' => $v['id'], 'name' => $v['name'], 'price_cents' => $v['price_cents'], 'take_away_price_cents' => $v['take_away_price_cents'],
                'is_available' => $v['is_available'], 'deposit' => $v['deposit'],
            ], $p['variants']),
        ];
    }

    /** Mag dit product in een menu op de kiosk? (Het hoeft zelf niet "op de kiosk" te staan.) @param array<string, mixed> $p */
    public static function allowedInMenu(array $p): bool
    {
        return !($p['contains_alcohol'] ?? false) && !($p['is_deposit'] ?? false) && !($p['is_token_card'] ?? false) && !($p['is_membership'] ?? false);
    }

    /** @param array<string, mixed> $m menu zoals DeviceCatalog het geeft @param array<int, array<string, mixed>> $products */
    private static function menuAllowed(array $m, array $products): bool
    {
        foreach ($m['slots'] as $s) {
            foreach ($s['options'] as $o) {
                if (!isset($products[$o['product_id']]) || !self::allowedInMenu($products[$o['product_id']])) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param array<string, mixed> $p product zoals DeviceCatalog het geeft */
    public static function allowed(array $p): bool
    {
        return ($p['on_kiosk'] ?? false) && !($p['contains_alcohol'] ?? false) && !($p['is_deposit'] ?? false)
            && !($p['is_token_card'] ?? false) && !($p['is_membership'] ?? false);
    }

    // ---------------------------------------------------------------- bestellen en betalen

    /**
     * Mandje → prijs (server) → betaling op de terminal. Idempotent op uuid.
     *
     * @param array<string, mixed> $device
     * @param array<string, mixed> $data uuid, service_mode, lines[{variant_id, quantity, modifier_ids?}], language?, method? (card|qr)
     * @return array<string, mixed>
     */
    public function create(array $device, array $data): array
    {
        $this->requireKiosk($device);
        $in = new Input($data);
        $uuid = strtolower((string) $in->string('uuid', true, 36));
        $mode = $in->oneOf('service_mode', ['eat_in', 'take_away'], true);
        $language = $in->oneOf('language', ['nl', 'fr', 'en'], false) ?? 'nl';
        $method = $in->oneOf('method', ['card', 'qr'], false) ?? 'card';
        $rawLines = $in->list('lines', true, self::MAX_LINES) ?? [];
        $in->validate();
        if (!Uuid::isValid($uuid)) {
            throw ValidationException::field('uuid', 'Ongeldige UUID.');
        }
        $existing = $this->find($device, $uuid);
        if ($existing !== null) {
            return $this->view($device, $existing);
        }
        if (($reason = $this->closedReason($device)) !== null) {
            throw HttpException::conflict('kiosk_closed', 'De kiosk neemt nu geen bestellingen aan.' . ($reason === 'closed' ? '' : ' (' . $reason . ')'));
        }
        if ($rawLines === []) {
            throw ValidationException::field('lines', 'Het mandje is leeg.');
        }
        if (!in_array($method, $this->methods($device), true)) {
            throw ValidationException::field('method', $method === 'qr' ? 'Betalen met een QR-code kan hier niet.' : 'Betalen met de kaart kan hier niet.');
        }
        $cart = $this->normalize($device, $rawLines);
        $lines = $this->orders->quote($device, (string) $mode, $this->withDeposits($device, $cart));
        $total = array_sum(array_map(static fn (array $l): int => ($l['unit_price_cents'] + $l['modifiers_price_cents']) * $l['quantity'], $lines));
        if ($total < 1) {
            throw ValidationException::field('lines', 'Niets te betalen.');
        }
        if ($total > (int) $device['kiosk_max_cents']) {
            throw ValidationException::field('lines', 'Dit is meer dan het maximum per bestelling aan de kiosk (' . number_format($device['kiosk_max_cents'] / 100, 2, ',', '.') . ' euro). Bestel aan de toog.');
        }
        $paymentUuid = self::derive($uuid, 'payment');
        $now = SystemClock::toDb($this->clock->now());
        try {
            $this->db->query(
                "INSERT INTO POS_kiosk_orders (uuid, organization_id, location_id, device_id, service_mode, language, cart, total_cents, pay_method, status, terminal_payment_uuid, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'paying', ?, ?)",
                [Uuid::toBinary($uuid), $device['organization_id'], $device['location_id'], $device['id'], $mode, $language,
                    json_encode($cart, JSON_THROW_ON_ERROR), $total, $method, Uuid::toBinary($paymentUuid), $now],
            );
        } catch (\PDOException $e) {
            if ($e->getCode() !== '23000' || ($existing = $this->find($device, $uuid)) === null) {
                throw $e;
            }

            return $this->view($device, $existing); // dubbele tik
        }
        $order = (array) $this->find($device, $uuid);
        try {
            $payment = ['uuid' => $paymentUuid, 'amount_cents' => $total, 'description' => 'Kiosk ' . $device['name']];
            if ($method === 'qr') {
                $this->terminals->startQr($device, $this->staff($device), $payment);
            } else {
                $this->terminals->start($device, $this->staff($device), $payment);
            }
        } catch (HttpException $e) {
            $this->update($order, ['status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 200)]);
            throw $e;
        }

        return $this->view($device, (array) $this->find($device, $uuid));
    }

    /**
     * Toestand opvragen (de kiosk vraagt dit elke seconde tijdens het betalen). Geslaagd → afwerken.
     *
     * @param array<string, mixed> $device
     * @return array<string, mixed>
     */
    public function show(array $device, string $uuid): array
    {
        $this->requireKiosk($device);
        $order = $this->find($device, $uuid) ?? throw HttpException::notFound();
        $order = $this->advance($device, $order);

        return $this->view($device, $order);
    }

    /** Annuleren door de klant (alleen zolang de terminal nog niet geslaagd is). @param array<string, mixed> $device @return array<string, mixed> */
    public function cancel(array $device, string $uuid): array
    {
        $this->requireKiosk($device);
        $order = $this->find($device, $uuid) ?? throw HttpException::notFound();
        if ($order['status'] === 'paying') {
            $p = $this->terminals->cancel($device, Uuid::toString($order['terminal_payment_uuid']));
            if ($p['status'] === 'succeeded') {
                return $this->view($device, $this->advance($device, $order)); // toch betaald: afwerken
            }
            if (in_array($p['status'], ['failed', 'cancelled'], true)) {
                $this->update($order, ['status' => 'cancelled']);
            }
        }

        return $this->view($device, (array) $this->find($device, $uuid));
    }

    /**
     * Volgende stap voor een bestelling: terminal opvragen, en na betaling afwerken.
     *
     * @param array<string, mixed> $device
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function advance(array $device, array $order): array
    {
        if ($order['status'] === 'paying') {
            $p = $this->terminals->show($device, Uuid::toString($order['terminal_payment_uuid']));
            if ($p['status'] === 'succeeded') {
                $this->update($order, ['status' => 'paid', 'paid_at' => SystemClock::toDb($this->clock->now())]);
                $order['status'] = 'paid';
            } elseif (in_array($p['status'], ['failed', 'cancelled'], true)) { // 'expired' = nog onzeker: verder opvragen
                $this->update($order, ['status' => 'cancelled', 'last_error' => mb_substr((string) ($p['reason'] ?? $p['status']), 0, 200)]);
                $order['status'] = 'cancelled';
            }
        }
        if ($order['status'] === 'paid') {
            $this->complete($device, $order);
            $order = (array) $this->find($device, Uuid::toString($order['uuid']));
        }

        return $order;
    }

    /**
     * Betaald → bestelling naar keuken en bar, ticket, klantenbon. Eén transactie: de bestelling en
     * het ticket bestaan samen of niet. Mislukt het (bv. product net uitverkocht of prijs gewijzigd),
     * dan blijft de bestelling "betaald" met de fout; de kassa ziet de betaling bij "betaald zonder
     * ticket" en handelt het af (terugbetalen of manueel afrekenen).
     *
     * @param array<string, mixed> $device
     * @param array<string, mixed> $order
     */
    private function complete(array $device, array $order): void
    {
        $uuid = Uuid::toString($order['uuid']);
        $staff = $this->staff($device);
        try {
            $ticket = $this->db->transaction(function () use ($device, $staff, $order, $uuid): ?array {
                $locked = $this->db->query('SELECT status FROM POS_kiosk_orders WHERE id = ? FOR UPDATE', [$order['id']])->fetchColumn();
                if ($locked !== 'paid') {
                    return null; // intussen al afgewerkt (kiosk en cron tegelijk)
                }
                $cart = json_decode((string) $order['cart'], true, 8, JSON_THROW_ON_ERROR);
                $sent = $this->orders->send($device, $staff, self::derive($uuid, 'order'), [
                    'batch_uuid' => self::derive($uuid, 'batch'),
                    'order' => ['order_type' => $order['service_mode'] === 'take_away' ? 'take_away' : 'counter', 'label' => 'Kiosk'],
                    'lines' => $this->withDeposits($device, $cart),
                ]);
                $lines = [];
                foreach ($sent['sends'] as $s) {
                    foreach ($s['lines'] as $l) {
                        if ($l['voided_at'] === null) {
                            $lines[] = ['order_line_id' => (int) $l['id'], 'quantity' => (int) $l['quantity']];
                        }
                    }
                }
                $ticket = $this->checkout->pay($device, $staff, [
                    'ticket_uuid' => self::derive($uuid, 'ticket'),
                    'lines' => $lines,
                    'payments' => [['method' => 'card', 'amount_cents' => (int) $order['total_cents'], 'terminal_payment_uuid' => Uuid::toString($order['terminal_payment_uuid'])]],
                ]);
                $orderId = (int) $this->db->query('SELECT id FROM POS_orders WHERE organization_id = ? AND uuid = ?', [$device['organization_id'], Uuid::toBinary(self::derive($uuid, 'order'))])->fetchColumn();
                $this->update($order, ['status' => 'completed', 'order_id' => $orderId, 'ticket_id' => $ticket['id'], 'order_number' => $sent['number'],
                    'completed_at' => SystemClock::toDb($this->clock->now()), 'last_error' => null]);

                return $ticket + ['pickup' => ['number' => $sent['number'], 'mode' => $order['service_mode']]];
            }, 3);
        } catch (\Throwable $e) {
            $message = $e instanceof HttpException || $e instanceof ValidationException ? $e->getMessage() : $e::class;
            if ($e instanceof ValidationException) {
                $message = implode(' ', $e->errors());
            }
            $this->db->query('UPDATE POS_kiosk_orders SET attempts = attempts + 1, last_error = ? WHERE id = ?', [mb_substr($message, 0, 200), $order['id']]);
            $this->logger?->warning('Kioskbestelling niet afgewerkt', ['kiosk_order_id' => $order['id'], 'error' => $e::class]);
            if ((int) $order['attempts'] + 1 >= self::MAX_ATTEMPTS) {
                $this->update($order, ['status' => 'failed']);
            }

            return;
        }
        if ($ticket !== null) {
            try {
                $this->printing->receipt($device, $staff, $ticket, false);
            } catch (\Throwable) {
                // Geen bonprinter of printer offline: het nummer staat ook op het scherm.
            }
        }
    }

    /**
     * Cron: betaalde maar niet afgewerkte bestellingen afwerken (kiosk viel weg na het betalen) en
     * te lang lopende betalingen opvolgen.
     *
     * @return int aantal behandelde bestellingen
     */
    public function housekeeping(): int
    {
        $now = $this->clock->now();
        $rows = $this->db->query(
            "SELECT k.*, d.name, d.type, d.status AS device_status, d.kiosk_user_id, d.kiosk_closed, d.kiosk_max_cents, d.kiosk_pay, d.kiosk_language
               FROM POS_kiosk_orders k JOIN POS_devices d ON d.organization_id = k.organization_id AND d.id = k.device_id
              WHERE (k.status = 'paid' OR (k.status = 'paying' AND k.created_at < ?)) ORDER BY k.id LIMIT 50",
            [SystemClock::toDb($now->modify('-30 seconds'))],
        )->fetchAll();
        foreach ($rows as $r) {
            $device = ['id' => (int) $r['device_id'], 'organization_id' => (int) $r['organization_id'], 'location_id' => (int) $r['location_id'],
                'name' => $r['name'], 'type' => $r['type'], 'kiosk_user_id' => $r['kiosk_user_id'], 'kiosk_closed' => $r['kiosk_closed'], 'kiosk_max_cents' => $r['kiosk_max_cents'],
                'kiosk_pay' => $r['kiosk_pay'], 'kiosk_language' => $r['kiosk_language']];
            $order = array_diff_key($r, array_flip(['name', 'type', 'device_status', 'kiosk_user_id', 'kiosk_closed', 'kiosk_max_cents', 'kiosk_pay', 'kiosk_language']));
            try {
                $order = $this->advance($device, $order);
                if ($order['status'] === 'paying' && strtotime($order['created_at'] . ' UTC') < $now->getTimestamp() - self::PAYING_TIMEOUT) {
                    $this->update($order, ['status' => 'cancelled', 'last_error' => $order['pay_method'] === 'qr' ? 'Niet betaald met de QR-code.' : 'Geen antwoord van de terminal.']);
                }
            } catch (\Throwable $e) {
                $this->logger?->warning('Kiosk: opvolgen mislukt', ['kiosk_order_id' => $order['id'], 'error' => $e::class]);
            }
        }

        return count($rows);
    }

    // ---------------------------------------------------------------- hulp

    /**
     * Regels nakijken: alleen producten die op de kiosk mogen. De prijs rekent OrderService.
     *
     * @param array<string, mixed> $device
     * @param list<mixed> $rawLines
     * @return list<array{variant_id: int, quantity: int, modifier_ids: list<int>}>
     */
    private function normalize(array $device, array $rawLines): array
    {
        $out = [];
        $errors = [];
        foreach ($rawLines as $i => $raw) {
            $li = new Input(is_array($raw) ? $raw : []);
            $variantId = $li->int('variant_id', true, 1);
            $qty = $li->int('quantity', true, 1, 20);
            $mods = $li->list('modifier_ids', false, 20) ?? [];
            $menu = is_array($raw) && is_array($raw['menu'] ?? null) ? $raw['menu'] : null;
            try {
                $li->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors["lines.$i.$f"] = $m;
                }
                continue;
            }
            $p = $this->db->query(
                "SELECT p.on_kiosk, p.contains_alcohol, p.is_deposit, p.is_token_card, p.is_membership FROM POS_product_variants v
                   JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id WHERE v.organization_id = ? AND v.id = ?",
                [$device['organization_id'], $variantId],
            )->fetch();
            $p = $p === false ? null : array_map('boolval', $p);
            if ($menu !== null) {
                // Sprint 26: onderdeel van een menu. Het menu moet op de kiosk staan; de rest (één
                // product per onderdeel, prijs) controleert OrderService.
                $menuId = is_int($menu['menu_id'] ?? null) ? $menu['menu_id'] : 0;
                $def = $menuId > 0 ? $this->menus->forSale($device['organization_id'], $menuId) : null;
                if ($p === null || $def === null || !$def['on_kiosk'] || !self::allowedInMenu($p) || !is_string($menu['group'] ?? null) || !is_int($menu['slot_id'] ?? null)) {
                    $errors["lines.$i.menu"] = 'Dit menu is niet te koop aan de kiosk.';
                    continue;
                }
                $out[] = ['variant_id' => (int) $variantId, 'quantity' => (int) $qty, 'modifier_ids' => array_values(array_filter($mods, 'is_int')),
                    'menu' => ['group' => strtolower($menu['group']), 'menu_id' => $menuId, 'slot_id' => $menu['slot_id']]];
                continue;
            }
            if ($p === null || !self::allowed($p)) {
                $errors["lines.$i.variant_id"] = 'Dit product is niet te koop aan de kiosk.';
                continue;
            }
            $out[] = ['variant_id' => (int) $variantId, 'quantity' => (int) $qty, 'modifier_ids' => array_values(array_filter($mods, 'is_int'))];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $out;
    }

    /**
     * Waarborg (bv. beker) automatisch mee, zoals de kassa het doet (Sprint 23).
     *
     * @param array<string, mixed> $device
     * @param list<array<string, mixed>> $cart
     * @return list<array<string, mixed>>
     */
    private function withDeposits(array $device, array $cart): array
    {
        $need = [];
        foreach ($cart as $l) {
            $d = $this->db->query(
                "SELECT v.deposit_variant_id, v.deposit_qty FROM POS_product_variants v
                   JOIN POS_product_variants dv ON dv.organization_id = v.organization_id AND dv.id = v.deposit_variant_id AND dv.status = 'active'
                   JOIN POS_products dp ON dp.organization_id = dv.organization_id AND dp.id = dv.product_id AND dp.status = 'active' AND dp.is_deposit = 1
                  WHERE v.organization_id = ? AND v.id = ?",
                [$device['organization_id'], $l['variant_id']],
            )->fetch();
            if ($d !== false && $d['deposit_variant_id'] !== null) {
                $need[(int) $d['deposit_variant_id']] = ($need[(int) $d['deposit_variant_id']] ?? 0) + $l['quantity'] * max(1, (int) $d['deposit_qty']);
            }
        }
        foreach ($need as $variantId => $qty) {
            while ($qty > 0) { // hooguit 99 per regel
                $cart[] = ['variant_id' => $variantId, 'quantity' => min(99, $qty), 'modifier_ids' => []];
                $qty -= 99;
            }
        }

        return $cart;
    }

    /** Technische medewerker van de kiosk: alleen bestellen en afrekenen. @param array<string, mixed> $device @return array<string, mixed> */
    private function staff(array $device): array
    {
        if ($device['kiosk_user_id'] === null) {
            throw HttpException::conflict('kiosk_not_ready', 'Deze kiosk heeft geen technische medewerker. Maak het toestel opnieuw aan.');
        }

        return ['id' => (int) $device['kiosk_user_id'], 'display_name' => 'Kiosk ' . $device['name'], 'permissions' => [Permission::ORDERS_CREATE, Permission::PAYMENTS_TAKE]];
    }

    /** @param array<string, mixed> $device */
    private function requireKiosk(array $device): void
    {
        if (($device['type'] ?? null) !== 'kiosk') {
            throw HttpException::forbidden('Dit toestel is geen kiosk.');
        }
    }

    /** @param array<string, mixed> $device @return array<string, mixed>|null */
    private function find(array $device, string $uuid): ?array
    {
        if (!Uuid::isValid($uuid)) {
            return null;
        }
        $r = $this->db->query('SELECT * FROM POS_kiosk_orders WHERE uuid = ? AND organization_id = ? AND device_id = ?', [Uuid::toBinary($uuid), $device['organization_id'], $device['id']])->fetch();

        return $r === false ? null : $r;
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $fields */
    private function update(array $order, array $fields): void
    {
        $sets = implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($fields)));
        $this->db->query("UPDATE POS_kiosk_orders SET $sets WHERE id = ?", [...array_values($fields), $order['id']]);
    }

    /** @param array<string, mixed> $device @param array<string, mixed> $order @return array<string, mixed> */
    private function view(array $device, array $order): array
    {
        $payment = null;
        if ($order['terminal_payment_uuid'] !== null && $order['status'] === 'paying') {
            try {
                $payment = $this->terminals->show($device, Uuid::toString($order['terminal_payment_uuid']));
            } catch (HttpException) {
                $payment = null;
            }
        }

        return [
            'uuid' => Uuid::toString($order['uuid']),
            'status' => $order['status'],
            'service_mode' => $order['service_mode'],
            'total_cents' => (int) $order['total_cents'],
            'method' => $order['pay_method'],
            // Sprint 26: de QR-code om te scannen, zolang er betaald moet worden.
            'qr' => $payment !== null && ($payment['qr_url'] ?? null) !== null ? self::qrImage((string) $payment['qr_url']) : null,
            'order_number' => $order['order_number'] !== null ? (int) $order['order_number'] : null,
            // Betaald maar (nog) niet afgewerkt: de klant gaat met dit scherm naar de toog.
            'problem' => $order['status'] === 'failed' || ($order['status'] === 'paid' && (int) $order['attempts'] > 0),
            'payment' => $payment !== null ? ['status' => $payment['status'], 'reason' => $payment['reason']] : null,
        ];
    }

    /** QR-code als afbeelding (data-URI, SVG), zoals de QR-kaartjes. */
    private static function qrImage(string $text): string
    {
        return (new \chillerlan\QRCode\QRCode(new \chillerlan\QRCode\QROptions(['outputBase64' => true, 'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M])))->render($text);
    }

    /** @param array<string, mixed> $device */
    private function businessDate(array $device): string
    {
        $l = $this->db->query('SELECT timezone, business_day_starts_at FROM POS_locations WHERE organization_id = ? AND id = ?', [$device['organization_id'], $device['location_id']])->fetch();

        return \App\Modules\Orders\BusinessDay::for($this->clock->now(), (string) $l['timezone'], (string) $l['business_day_starts_at']);
    }

    /** Vaste UUID afgeleid van de kioskbestelling (versie 8): zelfde bestelling = zelfde order en ticket. */
    public static function derive(string $uuid, string $purpose): string
    {
        $b = substr(hash('sha256', strtolower($uuid) . '|' . $purpose, true), 0, 16);
        $b[6] = chr((ord($b[6]) & 0x0F) | 0x80);
        $b[8] = chr((ord($b[8]) & 0x3F) | 0x80);

        return Uuid::toString($b);
    }
}
