<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use App\Core\Clock\ClockInterface;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Core\Uuid;
use App\Modules\Club\ClubRepository;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Catalog\TaxRateRepository;
use App\Modules\Organization\OrganizationRepository;
use DateTimeZone;
use PDOException;
use RuntimeException;

/**
 * Bestellen op een kassatoestel: versturen (idempotent), annuleren, overzetten, opdienen.
 *
 * $device = toestel uit DeviceAuth; $staff = aangemelde medewerker uit StaffAuth (met permissions).
 */
final class OrderService
{
    public const ORDER_TYPES = ['table', 'counter', 'take_away'];
    /** Sprint 14 (S8): delen van een gesplitste tafel. */
    public const PARTS = ['A', 'B', 'C', 'D'];
    private const MAX_LINES = 100;

    public function __construct(
        private Database $db,
        private OrderRepository $orders,
        private OrganizationRepository $organizations,
        private TaxRateRepository $taxRates,
        private ManagerApproval $approval,
        private AuditLogger $audit,
        private \App\Modules\Printing\PrintService $printing,
        private ClockInterface $clock,
        private \App\Modules\Stock\StockService $stock,
        private ClubRepository $club,
        private \App\Modules\Members\MemberService $members,
        private \App\Modules\Catalog\MenuService $menus,
    ) {
    }

    // ---------------------------------------------------------------- lezen

    /** @return array<string, mixed> */
    public function floor(array $device): array
    {
        return $this->orders->floorOverview($device['organization_id'], $device['location_id']);
    }

    /**
     * Product-id's voor de kassatab "★ Vaak": de 12 meest verkochte producten van de laatste 30 dagen.
     *
     * @param array<string, mixed> $device
     * @return list<int>
     */
    public function favorites(array $device): array
    {
        $since = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->modify('-30 days')->format('Y-m-d H:i:s');

        return $this->orders->bestSellers($device['organization_id'], $device['location_id'], $since, 12);
    }

    public function floorEtag(array $device): string
    {
        return '"floor-' . substr(hash('sha256', $device['location_id'] . '|' . $this->orders->maxEventId($device['location_id']) . '|'
            . $this->orders->floorFingerprint($device['organization_id'], $device['location_id'])), 0, 32) . '"';
    }

    /** @return array<string, mixed> */
    public function show(array $device, string $uuid): array
    {
        return $this->orders->orderView($device['organization_id'], $this->orderAtDevice($device, $uuid)['id']);
    }

    // ---------------------------------------------------------------- versturen

    /**
     * Verstuurt nieuwe regels. Idempotent: dezelfde batch_uuid nogmaals → zelfde resultaat, niets dubbel.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed> de bijgewerkte bestelling
     */
    public function send(array $device, array $staff, string $orderUuid, array $payload, ?OfflineContext $offline = null): array
    {
        if ($offline === null) {
            $this->requirePermission($staff, Permission::ORDERS_CREATE);
        } elseif (!in_array(Permission::ORDERS_CREATE, $staff['permissions'], true)) {
            $offline->flag('permission', ['permission' => Permission::ORDERS_CREATE, 'user_id' => $staff['id']]);
        }
        if (!Uuid::isValid($orderUuid)) {
            throw HttpException::notFound();
        }
        $org = $device['organization_id'];
        $in = new Input($payload);
        $batchUuid = (string) $in->string('batch_uuid', true, 36);
        $rawLines = $in->list('lines', true, self::MAX_LINES) ?? [];
        $in->validate();
        if (!Uuid::isValid($batchUuid)) {
            throw ValidationException::field('batch_uuid', 'Ongeldige UUID.');
        }
        if ($rawLines === []) {
            throw ValidationException::field('lines', 'Minstens één regel.');
        }

        // Al verwerkt? (bv. tweede poging na een verbroken verbinding)
        $existing = $this->orders->findBatchByUuid(Uuid::toBinary($batchUuid));
        if ($existing !== null) {
            return $this->replayBatch($device, $existing, $orderUuid);
        }

        $location = $this->location($device);
        // Sprint 21A: offline = de bedrijfsdag en btw van toen (de dag is door de sync al gekozen).
        $at = $offline?->occurredAt ?? $this->clock->now();
        $businessDate = $offline?->businessDate ?? BusinessDay::for($at, (string) $location['timezone'], (string) $location['business_day_starts_at']);
        $rates = $this->taxRates->ratesOn($at->setTimezone(new DateTimeZone((string) $location['timezone'])));

        try {
            return $this->db->transaction(function () use ($device, $staff, $org, $orderUuid, $payload, $batchUuid, $rawLines, $businessDate, $rates, $offline): array {
                $order = $this->orders->findOrderByUuid($org, Uuid::toBinary($orderUuid), true);
                $isNew = $order === null;
                if ($isNew) {
                    $order = $this->openOrder($device, $staff, $orderUuid, is_array($payload['order'] ?? null) ? $payload['order'] : [], $businessDate);
                } elseif ($order['location_id'] !== $device['location_id']) {
                    throw HttpException::notFound();
                } elseif ($order['status'] === 'merged') {
                    throw HttpException::conflict('order_merged', 'Deze tafel is samengevoegd met een andere tafel. Open die tafel.');
                } elseif ($order['status'] !== 'open') {
                    throw HttpException::conflict('order_closed', 'Deze bestelling is al afgesloten.');
                }

                $lines = $this->priceLines($device, $order, $rawLines, $rates, $offline);
                $batchId = $this->orders->insertBatch(Uuid::toBinary($batchUuid), $org, $order['id'], $staff['id'], $device['id']);

                // Per afdeling en gang één verzending (= één keukenbon / KDS-kaartje).
                $groups = [];
                foreach ($lines as $line) {
                    $groups[($line['production_area_id'] ?? 0) . '|' . ($line['course'] ?? 0)][] = $line;
                }
                $sequence = $this->orders->nextSendSequence($org, $order['id']);
                $stockLines = [];
                foreach ($groups as $groupLines) {
                    $first = $groupLines[0];
                    $sendId = $this->orders->insertSend($org, $device['location_id'], $order['id'], $batchId, $first['production_area_id'], $sequence++, $first['course']);
                    foreach ($groupLines as $line) {
                        $lineId = $this->orders->insertLine($org, $order['id'], $sendId, $line);
                        $stockLines[] = ['line_id' => $lineId, 'variant_id' => (int) $line['variant_id'], 'quantity' => (int) $line['quantity']];
                    }
                    $this->orders->event($org, $device['location_id'], 'send.created', $order['id'], $sendId, null, $staff['id'], $device['id'],
                        ['lines' => count($groupLines)] + ($offline !== null ? ['offline' => true, 'occurred_at' => $offline->occurredAt->format(DATE_ATOM)] : []));
                    if ($offline !== null && !$offline->kitchenFresh) {
                        // Sprint 21A: te oud voor de keuken (al afgeroepen tijdens de storing): als geserveerd boeken, geen bon.
                        $this->orders->setSendStatus($org, $sendId, 'served', $staff['id']);
                        continue;
                    }
                    // Keukenbon in dezelfde transactie: geen verzending zonder bon en omgekeerd (F4, F7).
                    $this->printing->kitchenSend($org, $device['location_id'], $sendId, $staff['display_name'] ?? null, $staff['id']);
                }

                // Voorraad (Sprint 8, I11): af bij versturen, in dezelfde transactie.
                $this->stock->consume($org, $device['location_id'], $stockLines, $staff['id'], $device['id']);

                return $this->orders->orderView($org, $order['id']) + ['created' => $isNew];
            }, 3); // deadlock bij veel kassa's tegelijk: opnieuw (keukenbon en voorraad zitten ook in de database)
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
            // Gelijktijdig dezelfde batch (dubbele tik) → het andere verzoek won: hetzelfde antwoord geven.
            $existing = $this->orders->findBatchByUuid(Uuid::toBinary($batchUuid));
            if ($existing !== null) {
                return $this->replayBatch($device, $existing, $orderUuid);
            }
            if (str_contains($e->getMessage(), 'uq_pos_orders_open_table')) {
                throw HttpException::conflict('table_occupied', 'Aan deze tafel loopt al een bestelling. Open die bestelling.');
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $meta @return array<string, mixed> */
    /**
     * Sprint 25: prijs van een bestelling berekenen zonder ze te bewaren (kiosk: eerst betalen,
     * dan pas naar de keuken). Dezelfde regels als bij versturen; de server rekent altijd.
     *
     * @param list<mixed> $rawLines
     * @return list<array<string, mixed>> regels met unit_price_cents en modifiers_price_cents
     */
    public function quote(array $device, string $serviceMode, array $rawLines): array
    {
        $location = $this->location($device);
        $rates = $this->taxRates->ratesOn($this->clock->now()->setTimezone(new DateTimeZone((string) $location['timezone'])));

        return $this->priceLines($device, ['service_mode' => $serviceMode === 'take_away' ? 'take_away' : 'eat_in', 'is_member' => false], $rawLines, $rates);
    }

    private function openOrder(array $device, array $staff, string $orderUuid, array $meta, string $businessDate): array
    {
        $in = new Input($meta);
        $type = $in->oneOf('order_type', self::ORDER_TYPES, true);
        $tableId = $in->int('table_id', $type === 'table', 1);
        $covers = $in->int('covers', false, 1, 99);
        $note = $in->string('note', false, 200);
        $label = $in->string('label', false, 30);
        $part = $in->oneOf('table_part', self::PARTS, false) ?? 'A';
        $isMember = ($meta['is_member'] ?? false) === true;
        $memberId = isset($meta['member_id']) && is_int($meta['member_id']) ? $meta['member_id'] : null;
        try {
            $in->validate();
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors() as $f => $m) {
                $errors["order.$f"] = $m;
            }
            throw new ValidationException($errors);
        }
        if ($type !== 'table') {
            $tableId = null;
        } elseif (!$this->tableIsUsable($device, (int) $tableId)) {
            throw ValidationException::field('order.table_id', 'Onbekende of inactieve tafel.');
        } elseif (!in_array($part, $this->allowedParts($device, (int) $tableId), true)) {
            throw ValidationException::field('order.table_part', 'Deze tafel kan niet in zoveel delen gesplitst worden.');
        }
        $org = $device['organization_id'];
        // Zoals in Sprint 9: "lid" zonder ledenprijzen wordt stil genegeerd bij een nieuwe bestelling.
        [$isMember, $memberId] = $memberId !== null || ($isMember && $this->club->memberPricesEnabled($org)) ? $this->resolveMember($org, $isMember, $memberId) : [false, null];
        $number = $this->orders->nextOrderNumber($device['location_id'], $businessDate);
        $id = $this->orders->insertOrder([
            'uuid' => Uuid::toBinary($orderUuid), 'organization_id' => $org, 'location_id' => $device['location_id'],
            'business_date' => $businessDate, 'order_number' => $number, 'order_type' => $type,
            'service_mode' => $type === 'take_away' ? 'take_away' : 'eat_in', 'table_id' => $tableId,
            'table_part' => $type === 'table' ? $part : 'A', 'label' => $label !== null && trim($label) !== '' ? trim($label) : null,
            'covers' => $covers, 'note' => $note, 'user_id' => $staff['id'], 'device_id' => $device['id'],
            'is_member' => $isMember && $this->club->memberPricesEnabled($device['organization_id']),
            'member_id' => $memberId,
        ]);
        $this->orders->event($org, $device['location_id'], 'order.opened', $id, null, null, $staff['id'], $device['id'], ['number' => $number, 'type' => $type, 'part' => $type === 'table' ? $part : null]);

        return (array) $this->orders->findOrder($org, $id);
    }

    /**
     * Valideert regels tegen de catalogus en maakt de prijs-/btw-momentopname.
     *
     * @param list<mixed> $rawLines
     * @param array<string, array{rate_basis_points: int, description: string}> $rates
     * @return list<array<string, mixed>>
     */
    private function priceLines(array $device, array $order, array $rawLines, array $rates, ?OfflineContext $offline = null): array
    {
        $org = $device['organization_id'];
        $serviceMode = (string) $order['service_mode'];
        // Sprint 9: evenementprijs > ledenprijs > prijs van de vestiging > basisprijs.
        $event = $this->club->activeEvent($org, $device['location_id']);
        $member = $order['is_member'] && $this->club->memberPricesEnabled($org);
        $out = [];
        $errors = [];
        $seenUuids = [];
        foreach ($rawLines as $i => $raw) {
            $in = new Input(is_array($raw) ? $raw : []);
            $variantId = $in->int('variant_id', true, 1);
            $quantity = $in->int('quantity', true, 1, 99);
            $modifierIds = $in->list('modifier_ids', false, 20) ?? [];
            $note = $in->string('note', false, 120);
            $course = $in->int('course', false, 1, 9);
            // Sprint 21A: het toestel geeft de regel-UUID (ook online, zodat een offline afrekening de
            // regel terugvindt) en offline de prijs zoals aangerekend (online genegeerd: de server rekent).
            $lineUuid = $in->string('uuid', $offline !== null, 36);
            $charged = $offline !== null ? $in->int('charged_unit_cents', true, 0, 10_000_000) : null;
            // Sprint 26: onderdeel van een menu {group (uuid), menu_id, slot_id}; prijs volgt hieronder.
            $menuRef = is_array($raw) && is_array($raw['menu'] ?? null) ? $raw['menu'] : null;
            try {
                $in->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors["lines.$i.$f"] = $m;
                }
                continue;
            }
            if ($lineUuid !== null && !Uuid::isValid($lineUuid)) {
                $errors["lines.$i.uuid"] = 'Ongeldige UUID.';
                continue;
            }
            if ($lineUuid !== null) {
                $lineUuid = strtolower($lineUuid);
                if (isset($seenUuids[$lineUuid]) || $this->db->query('SELECT 1 FROM POS_order_lines WHERE uuid = ?', [Uuid::toBinary($lineUuid)])->fetchColumn() !== false) {
                    $errors["lines.$i.uuid"] = 'Deze regel bestaat al.';
                    continue;
                }
                $seenUuids[$lineUuid] = true;
            }
            $v = $this->orders->variantForSale($org, (int) $variantId, $device['location_id'], $event['id'] ?? null);
            if ($v === null) {
                $errors["lines.$i.variant_id"] = 'Product niet (meer) beschikbaar in de catalogus.';
                continue;
            }
            $label = $v['variant_name'] !== null ? $v['product_name'] . ' ' . $v['variant_name'] : $v['product_name'];
            $unavailable = match (true) {
                $v['variant_status'] !== 'active' || $v['product_status'] !== 'active' || !(bool) $v['category_active'] => 'Product niet (meer) beschikbaar in de catalogus.',
                $v['is_available'] !== null && !(bool) $v['is_available'] => "Uitverkocht: $label.",
                (bool) $v['only_in_events'] && $v['in_event'] === null => "Alleen te koop tijdens een evenement: $label.",
                default => null,
            };
            if ($unavailable !== null) {
                if ($offline === null) {
                    $errors["lines.$i.variant_id"] = $unavailable;
                    continue;
                }
                $offline->flag('unavailable', ['product' => $label, 'reason' => $unavailable]); // verkocht is verkocht
            }

            // Extra's: alleen uit gekoppelde, actieve groepen, met min/max per groep.
            $groups = $this->orders->modifierGroupsForProduct($org, (int) $v['product_id']);
            $chosen = [];
            $perGroup = array_fill_keys(array_keys($groups), 0);
            $modifierError = null;
            foreach ($modifierIds as $modifierId) {
                $found = null;
                foreach ($groups as $gid => $g) {
                    if (is_int($modifierId) && isset($g['modifiers'][$modifierId])) {
                        $found = $gid;
                    }
                }
                if ($found === null || isset($chosen[$modifierId])) {
                    $modifierError = 'Ongeldige of dubbele extra.';
                    break;
                }
                $perGroup[$found]++;
                $chosen[$modifierId] = ['id' => $modifierId] + $groups[$found]['modifiers'][$modifierId];
            }
            foreach ($groups as $gid => $g) {
                if ($modifierError === null && ($perGroup[$gid] < $g['min'] || $perGroup[$gid] > $g['max'])) {
                    $modifierError = $g['min'] === $g['max']
                        ? sprintf('Kies precies %d bij "%s".', $g['min'], $g['name'])
                        : sprintf('Kies %d tot %d bij "%s".', $g['min'], $g['max'], $g['name']);
                }
            }
            if ($modifierError !== null) {
                $errors["lines.$i.modifier_ids"] = $modifierError;
                continue;
            }

            $price = $v['location_price_cents'] !== null ? (int) $v['location_price_cents'] : (int) $v['price_cents'];
            if ($serviceMode === 'take_away' && $v['take_away_price_cents'] !== null) {
                $price = (int) $v['take_away_price_cents'];
            }
            $source = 'normal';
            if ($v['in_event'] !== null && $v['event_price_cents'] !== null) {
                [$price, $source] = [(int) $v['event_price_cents'], 'event'];
            } elseif ($member && $v['member_price_cents'] !== null) {
                [$price, $source] = [(int) $v['member_price_cents'], 'member'];
            }
            $modifiersPrice = array_sum(array_column($chosen, 'price_delta_cents'));
            if ($charged !== null && $charged !== $price + $modifiersPrice) {
                // Sprint 21A: de klant betaalde de prijs van toen; het verschil is een markering.
                // (Een menuonderdeel heeft een eigen prijs: dat vergelijkt applyMenus per menu.)
                if ($menuRef === null) {
                    $offline?->flag('price_changed', ['product' => $label, 'charged_cents' => $charged, 'current_cents' => $price + $modifiersPrice]);
                }
                if ($charged >= $modifiersPrice) {
                    $price = $charged - $modifiersPrice;
                } else {
                    [$price, $modifiersPrice] = [$charged, 0];
                }
            }
            $prepaid = (bool) $v['is_token_card'];
            $deposit = (bool) $v['is_deposit'];
            $taxLabel = $serviceMode === 'take_away' ? (string) $v['tax_label_take_away'] : (string) $v['tax_label_eat_in'];
            if (!isset($rates[$taxLabel])) {
                throw new RuntimeException("Geen geldig btw-tarief voor label $taxLabel.");
            }
            $out[] = [
                'variant_id' => (int) $variantId,
                'product_name' => (string) $v['product_name'],
                'variant_name' => $v['variant_name'],
                'quantity' => (int) $quantity,
                'unit_price_cents' => $price,
                'modifiers_price_cents' => $modifiersPrice,
                'uuid' => $lineUuid,
                'modifiers' => array_values($chosen),
                'tax_label' => $taxLabel,
                'tax_rate_basis_points' => $rates[$taxLabel]['rate_basis_points'],
                'note' => $note,
                'course' => $course,
                'production_area_id' => $v['production_area_id'] !== null ? (int) $v['production_area_id'] : null,
                'price_source' => $source,
                // Sprint 23: een waarborg betaal je nooit met vakjes.
                'token_count' => !$prepaid && !$deposit && $v['token_count'] !== null ? (int) $v['token_count'] : null,
                'is_prepaid' => $prepaid,
                'is_deposit' => $deposit,
                '_menu' => $menuRef !== null ? ['index' => $i] + $menuRef : null,
                '_charged' => $charged !== null,
            ];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $out = $this->applyMenus($device['organization_id'], $serviceMode, $out, $offline);

        return array_map(static function (array $l): array {
            unset($l['_menu'], $l['_charged']);

            return $l;
        }, $out);
    }

    /**
     * Sprint 26: regels van eenzelfde verkocht menu nakijken en de menuprijs over de onderdelen
     * verdelen (in verhouding tot hun gewone prijs; meerprijzen van een keuze en extra's komen
     * erbovenop). Zonder internet blijft de prijs zoals de kassa ze toen rekende (markering bij
     * een verschil), zoals bij gewone regels.
     *
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private function applyMenus(int $org, string $serviceMode, array $lines, ?OfflineContext $offline): array
    {
        $groups = [];
        foreach ($lines as $k => $l) {
            if ($l['_menu'] !== null) {
                $groups[(string) ($l['_menu']['group'] ?? '')][] = $k;
            }
        }
        $errors = [];
        foreach ($groups as $group => $keys) {
            $first = $lines[$keys[0]]['_menu'];
            $menuId = is_int($first['menu_id'] ?? null) ? $first['menu_id'] : 0;
            $menu = $menuId > 0 ? $this->menus->forSale($org, $menuId) : null;
            $problem = match (true) {
                !Uuid::isValid($group) => 'Ongeldig menu.',
                $menu === null => 'Dit menu is niet (meer) te koop.',
                default => null,
            };
            $seen = [];
            $quantity = $lines[$keys[0]]['quantity'];
            foreach ($keys as $k) {
                if ($problem !== null) {
                    break;
                }
                $ref = $lines[$k]['_menu'];
                $slotId = is_int($ref['slot_id'] ?? null) ? $ref['slot_id'] : 0;
                $problem = match (true) {
                    ($ref['menu_id'] ?? null) !== $menuId => 'Ongeldig menu.',
                    $lines[$k]['quantity'] !== $quantity => 'Alle onderdelen van een menu hebben hetzelfde aantal.',
                    !isset($menu['slots'][$slotId]) || isset($seen[$slotId]) => 'Kies precies één product per onderdeel van het menu.',
                    !array_key_exists($lines[$k]['variant_id'], $menu['slots'][$slotId]) => sprintf('"%s" hoort niet bij menu "%s".', $lines[$k]['product_name'], $menu['name']),
                    $lines[$k]['is_deposit'] || $lines[$k]['is_prepaid'] => 'Ongeldig onderdeel van een menu.',
                    default => null,
                };
                $seen[$slotId] = true;
            }
            if ($problem === null && count($seen) !== count($menu['slots'])) {
                $problem = sprintf('Kies een product voor elk onderdeel van menu "%s".', $menu['name']);
            }
            if ($problem !== null) {
                if ($offline === null) {
                    $errors['lines.' . $lines[$keys[0]]['_menu']['index'] . '.menu'] = $problem;
                    continue;
                }
                // Zonder internet verkocht is verkocht: gewone regels aan de prijs van toen, met een markering.
                $offline->flag('unavailable', ['product' => 'menu', 'reason' => $problem]);
                continue;
            }
            $price = $serviceMode === 'take_away' && $menu['take_away_price_cents'] !== null ? $menu['take_away_price_cents'] : $menu['price_cents'];
            $parts = \App\Modules\Catalog\MenuMath::allocate($price, array_map(static fn (int $k): int => $lines[$k]['unit_price_cents'], $keys));
            foreach ($keys as $n => $k) {
                $extra = $menu['slots'][$lines[$k]['_menu']['slot_id']][$lines[$k]['variant_id']];
                if (!$lines[$k]['_charged']) {
                    $lines[$k]['unit_price_cents'] = $parts[$n] + $extra;
                }
                $lines[$k]['price_source'] = 'menu';
                $lines[$k]['token_count'] = null; // een menu betaal je niet met vakjes
                $lines[$k]['menu_id'] = $menu['id'];
                $lines[$k]['menu_group'] = strtolower($group);
                $lines[$k]['menu_name'] = $menu['name'];
            }
            if ($offline !== null) {
                $charged = array_sum(array_map(static fn (int $k): int => $lines[$k]['unit_price_cents'], $keys));
                $expected = $price + array_sum(array_map(static fn (int $k): int => $menu['slots'][$lines[$k]['_menu']['slot_id']][$lines[$k]['variant_id']], $keys));
                if ($charged !== $expected) {
                    $offline->flag('price_changed', ['product' => 'Menu ' . $menu['name'], 'charged_cents' => $charged, 'current_cents' => $expected]);
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $lines;
    }

    /** @param array{id: int, organization_id: int, order_id: int} $batch @return array<string, mixed> */
    private function replayBatch(array $device, array $batch, string $orderUuid): array
    {
        $order = $batch['organization_id'] === $device['organization_id'] ? $this->orders->findOrder($device['organization_id'], $batch['order_id']) : null;
        if ($order === null || Uuid::toString($order['uuid']) !== strtolower($orderUuid)) {
            throw HttpException::conflict('batch_reused', 'Deze verzending hoort bij een andere bestelling.');
        }

        return $this->orders->orderView($device['organization_id'], $order['id']) + ['created' => false, 'replayed' => true];
    }

    // ---------------------------------------------------------------- correcties

    /**
     * Annuleert een verstuurde regel. Zonder orders.void is goedkeuring nodig: een manager geeft
     * de eigen PIN in op hetzelfde toestel (approver_user_id + approver_pin).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function voidLine(array $device, array $staff, int $lineId, array $data): array
    {
        $this->requirePermission($staff, Permission::ORDERS_CREATE);
        $org = $device['organization_id'];
        $line = $this->orders->findLine($org, $lineId);
        if ($line === null || (int) $line['location_id'] !== $device['location_id']) {
            throw HttpException::notFound();
        }
        if ($line['order_status'] !== 'open') {
            throw HttpException::conflict('order_closed', 'Deze bestelling is al afgesloten.');
        }
        if ($line['voided_at'] !== null) {
            throw HttpException::conflict('already_voided', 'Deze regel is al geannuleerd.');
        }
        $reason = $this->reason($data);
        $approverId = $this->approver($device, $staff, $data);

        $this->db->transaction(function () use ($org, $device, $staff, $line, $lineId, $reason, $approverId): void {
            $this->orders->findOrder($org, (int) $line['order_id'], true); // vergrendelt t.o.v. gelijktijdig afrekenen
            // Sprint 26: een menu annuleer je in zijn geheel (de menuprijs is over de onderdelen verdeeld).
            $targets = $line['menu_group'] !== null ? $this->orders->menuGroupLines($org, (int) $line['order_id'], (string) $line['menu_group']) : [$line];
            $ids = array_map(static fn (array $l): int => (int) $l['id'], $targets);
            if (array_sum($this->orders->paidQuantities($org, $ids)) > 0) {
                throw HttpException::conflict('line_paid', $line['menu_group'] !== null
                    ? 'Een deel van dit menu is al afgerekend; het menu kan niet meer geannuleerd worden.'
                    : 'Deze regel is al (deels) afgerekend en kan niet meer geannuleerd worden.');
            }
            foreach ($targets as $t) {
                if (!$this->orders->voidLine($org, (int) $t['id'], $staff['id'], $approverId, $reason)) {
                    throw HttpException::conflict('already_voided', 'Deze regel is al geannuleerd.');
                }
                $this->orders->event($org, $device['location_id'], 'line.voided', (int) $line['order_id'], (int) $t['send_id'], (int) $t['id'], $staff['id'], $device['id'], ['reason' => $reason]);
            }
            $this->stock->restore($org, $device['location_id'], $ids, $staff['id'], $device['id']);
            $this->printing->voids($org, $device['location_id'], $ids, $reason, $staff['display_name'] ?? null, $staff['id']);
            $this->audit->record($org, 'order.line.voided', $device['location_id'], $staff['id'], $device['id'], 'order_line', $lineId, [
                'product' => $line['menu_group'] !== null ? 'Menu ' . $line['menu_name'] : trim($line['product_name'] . ' ' . ($line['variant_name'] ?? '')),
                'quantity' => (int) $line['quantity'], 'reason' => $reason, 'approved_by' => $approverId,
            ] + ($line['menu_group'] !== null ? ['lines' => $ids] : []));
        });

        return $this->orders->orderView($org, (int) $line['order_id']);
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function cancelOrder(array $device, array $staff, string $uuid, array $data): array
    {
        $this->requirePermission($staff, Permission::ORDERS_CREATE);
        $order = $this->orderAtDevice($device, $uuid);
        $reason = $this->reason($data);
        $approverId = $this->approver($device, $staff, $data);
        $org = $device['organization_id'];

        $this->db->transaction(function () use ($org, $device, $staff, $order, $reason, $approverId): void {
            $locked = $this->orders->findOrder($org, $order['id'], true);
            if ($locked === null || $locked['status'] !== 'open') {
                throw HttpException::conflict('order_closed', 'Deze bestelling is al afgesloten.');
            }
            if (array_sum($this->orders->paidQuantities($org, $this->orders->activeLineIds($org, $order['id']))) > 0) {
                throw HttpException::conflict('order_partly_paid', 'Deze bestelling is al deels afgerekend; annuleer alleen de onbetaalde regels.');
            }
            $voided = 0;
            $voidedIds = [];
            foreach ($this->orders->activeLineIds($org, $order['id']) as $lineId) {
                if ($this->orders->voidLine($org, $lineId, $staff['id'], $approverId, $reason)) {
                    $voided++;
                    $voidedIds[] = $lineId;
                }
            }
            if ($voidedIds !== []) {
                $this->printing->voids($org, $device['location_id'], $voidedIds, $reason, $staff['display_name'] ?? null, $staff['id']);
                $this->stock->restore($org, $device['location_id'], $voidedIds, $staff['id'], $device['id']);
            }
            $this->orders->setOrderStatus($org, $order['id'], 'cancelled');
            $this->orders->event($org, $device['location_id'], 'order.cancelled', $order['id'], null, null, $staff['id'], $device['id'], ['reason' => $reason]);
            $this->audit->record($org, 'order.cancelled', $device['location_id'], $staff['id'], $device['id'], 'order', $order['id'], [
                'number' => $order['order_number'], 'voided_lines' => $voided, 'reason' => $reason, 'approved_by' => $approverId,
            ]);
        });

        return $this->orders->orderView($org, $order['id']);
    }

    /** @return array<string, mixed> */
    public function moveOrder(array $device, array $staff, string $uuid, int $tableId): array
    {
        $this->requirePermission($staff, Permission::ORDERS_CREATE);
        $order = $this->orderAtDevice($device, $uuid);
        $org = $device['organization_id'];
        if ($order['status'] !== 'open' || $order['order_type'] !== 'table') {
            throw HttpException::conflict('not_movable', 'Alleen een open tafelbestelling kan verplaatst worden.');
        }
        if (!$this->tableIsUsable($device, $tableId)) {
            throw ValidationException::field('table_id', 'Onbekende of inactieve tafel.');
        }
        if ($tableId === $order['table_id']) {
            return $this->orders->orderView($org, $order['id']);
        }
        try {
            $this->db->transaction(function () use ($org, $device, $staff, $order, $tableId): void {
                if ($this->orders->openParts($org, $tableId) !== []) {
                    throw HttpException::conflict('table_occupied', 'Aan die tafel loopt al een bestelling.');
                }
                $this->orders->moveOrder($org, $order['id'], $tableId, 'A');
                $this->orders->event($org, $device['location_id'], 'order.moved', $order['id'], null, null, $staff['id'], $device['id'], ['from' => $order['table_id'], 'to' => $tableId]);
            });
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw HttpException::conflict('table_occupied', 'Aan die tafel loopt al een bestelling.');
            }
            throw $e;
        }

        return $this->orders->orderView($org, $order['id']);
    }

    /**
     * Sprint 9 (B3): ledenprijs aan of uit voor deze bestelling. Geldt voor regels die daarna
     * verstuurd worden; verstuurde regels houden hun prijs (momentopname).
     *
     * @return array<string, mixed>
     */
    public function setMember(array $device, array $staff, string $uuid, bool $isMember, ?int $memberId = null): array
    {
        $this->requirePermission($staff, Permission::ORDERS_CREATE);
        $org = $device['organization_id'];
        $order = $this->orderAtDevice($device, $uuid);
        if ($order['status'] !== 'open') {
            throw HttpException::conflict('order_closed', 'Deze bestelling is al afgesloten.');
        }
        [$isMember, $memberId] = $this->resolveMember($org, $isMember, $memberId);
        if ($order['is_member'] !== $isMember || $order['member_id'] !== $memberId) {
            $this->db->transaction(function () use ($org, $device, $staff, $order, $isMember, $memberId): void {
                $this->db->query('UPDATE POS_orders SET is_member = ?, member_id = ? WHERE organization_id = ? AND id = ?', [(int) $isMember, $memberId, $org, $order['id']]);
                $this->orders->event($org, $device['location_id'], 'order.member', $order['id'], null, null, $staff['id'], $device['id'], ['is_member' => $isMember, 'member_id' => $memberId]);
            });
        }

        return $this->orders->orderView($org, $order['id']);
    }

    /**
     * Sprint 12: ledenprijs alleen voor een geldig lid; met "lid kiezen verplicht" geen anonieme ledenprijs.
     * Een lid koppelen kan ook zonder ledenprijzen (voor het saldo of het lidgeld).
     *
     * @return array{bool, ?int} ledenprijs, lid
     */
    private function resolveMember(int $org, bool $isMember, ?int $memberId): array
    {
        $settings = $this->members->settings($org);
        if ($memberId !== null) {
            if (!$settings['enabled']) {
                throw HttpException::conflict('feature_off', 'Ledenbeheer staat uit.');
            }
            $m = $this->members->find($org, $memberId);
            if ($m === null || $m['status'] === 'anonymized') {
                throw ValidationException::field('member_id', 'Onbekend lid.');
            }

            return [$settings['member_prices_enabled'] && $this->members->isValid($m), (int) $m['id']];
        }
        if ($isMember) {
            if (!$settings['member_prices_enabled']) {
                throw HttpException::conflict('member_prices_off', 'Ledenprijzen staan uit (Beheer → Vereniging).');
            }
            if ($settings['members_required']) {
                throw HttpException::conflict('member_required', 'Kies het lid (zoeken of de lidkaart scannen).');
            }
        }

        return [$isMember, null];
    }

    // ---------------------------------------------------------------- Sprint 14: delen en naam

    /**
     * Naam van de rekening (bv. "Jan") en het aantal gasten. Leeg = geen naam.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function setLabel(array $device, array $staff, string $uuid, array $data): array
    {
        $this->requirePermission($staff, Permission::ORDERS_CREATE);
        $order = $this->orderAtDevice($device, $uuid);
        if ($order['status'] !== 'open') {
            throw HttpException::conflict('order_closed', 'Deze bestelling is al afgesloten.');
        }
        $in = new Input($data);
        $label = $in->string('label', false, 30);
        $covers = array_key_exists('covers', $data) ? $in->int('covers', false, 1, 99) : $order['covers'];
        $in->validate();
        $label = $label !== null && trim($label) !== '' ? trim($label) : null;
        $org = $device['organization_id'];
        $this->db->transaction(function () use ($org, $device, $staff, $order, $label, $covers): void {
            $this->orders->setLabel($org, $order['id'], $label, $covers);
            // Geen naam in het logboek (privacy): alleen dat er een is.
            $this->orders->event($org, $device['location_id'], 'order.label', $order['id'], null, null, $staff['id'], $device['id'], ['has_label' => $label !== null, 'covers' => $covers]);
        });

        return $this->orders->orderView($org, $order['id']);
    }

    /**
     * Sprint 14 (S8): een tafel splitsen. Er komt een nieuwe, aparte rekening op dezelfde tafel
     * (het eerste vrije deel: B, C of D); de gekozen regels verhuizen mee (mag leeg zijn).
     *
     * @param array<string, mixed> $data new_uuid, line_ids, label
     * @return array<string, mixed> de nieuwe bestelling
     */
    public function split(array $device, array $staff, string $uuid, array $data): array
    {
        $this->requirePermission($staff, Permission::ORDERS_CREATE);
        $source = $this->orderAtDevice($device, $uuid);
        if ($source['status'] !== 'open' || $source['order_type'] !== 'table') {
            throw HttpException::conflict('not_splittable', 'Alleen een open tafelbestelling kan gesplitst worden.');
        }
        $in = new Input($data);
        $newUuid = (string) $in->string('new_uuid', true, 36);
        $lineIds = array_values(array_unique(array_map('intval', array_filter($in->list('line_ids', false, 200) ?? [], 'is_int'))));
        $label = $in->string('label', false, 30);
        $in->validate();
        if (!Uuid::isValid($newUuid)) {
            throw ValidationException::field('new_uuid', 'Ongeldige UUID.');
        }
        $org = $device['organization_id'];
        $existing = $this->orders->findOrderByUuid($org, Uuid::toBinary($newUuid));
        if ($existing !== null) {
            // Tweede poging (bv. verbroken verbinding): zelfde antwoord.
            if ($existing['table_id'] !== $source['table_id'] || $existing['location_id'] !== $device['location_id']) {
                throw HttpException::conflict('uuid_reused', 'Deze bestelling bestaat al.');
            }

            return $this->orders->orderView($org, $existing['id']);
        }
        $location = $this->location($device);
        $businessDate = BusinessDay::for($this->clock->now(), (string) $location['timezone'], (string) $location['business_day_starts_at']);

        try {
            $newId = $this->db->transaction(function () use ($org, $device, $staff, $source, $newUuid, $lineIds, $label, $businessDate): int {
                $locked = $this->orders->findOrder($org, $source['id'], true);
                if ($locked === null || $locked['status'] !== 'open') {
                    throw HttpException::conflict('order_closed', 'Deze bestelling is intussen afgesloten.');
                }
                $taken = $this->orders->openParts($org, (int) $source['table_id']);
                $free = array_values(array_diff($this->allowedParts($device, (int) $source['table_id']), $taken));
                if ($free === []) {
                    throw HttpException::conflict('no_free_part', 'Deze tafel is al in het maximum aantal delen gesplitst.');
                }
                $this->checkMovableLines($org, $source['id'], $lineIds);
                $number = $this->orders->nextOrderNumber($device['location_id'], $businessDate);
                $id = $this->orders->insertOrder([
                    'uuid' => Uuid::toBinary($newUuid), 'organization_id' => $org, 'location_id' => $device['location_id'],
                    'business_date' => $businessDate, 'order_number' => $number, 'order_type' => 'table',
                    'service_mode' => $source['service_mode'], 'table_id' => $source['table_id'], 'table_part' => $free[0],
                    'covers' => null, 'note' => null, 'label' => $label !== null && trim($label) !== '' ? trim($label) : null,
                    'user_id' => $staff['id'], 'device_id' => $device['id'], 'is_member' => false, 'member_id' => null,
                ]);
                $this->orders->moveLines($org, $lineIds, $id);
                $payload = ['from_order' => $source['order_number'], 'table' => $source['table_id'], 'part' => $free[0], 'lines' => count($lineIds)];
                $this->orders->event($org, $device['location_id'], 'order.opened', $id, null, null, $staff['id'], $device['id'], ['number' => $number, 'type' => 'table', 'part' => $free[0]]);
                $this->orders->event($org, $device['location_id'], 'order.split', $source['id'], null, null, $staff['id'], $device['id'], $payload + ['into_order' => $number]);
                $this->audit->record($org, 'order.split', $device['location_id'], $staff['id'], $device['id'], 'order', $id, $payload);

                return $id;
            });
        } catch (PDOException $e) {
            if ($e->getCode() === '23000' && str_contains($e->getMessage(), 'uq_pos_orders_open_table')) {
                throw HttpException::conflict('table_occupied', 'Iemand anders splitste deze tafel net. Probeer opnieuw.');
            }
            throw $e;
        }

        return $this->orders->orderView($org, $newId);
    }

    /**
     * Sprint 14 (S8): regels naar een andere open bestelling van deze vestiging (bv. van 5A naar 5B).
     * Alleen regels die nog niet (deels) afgerekend zijn.
     *
     * @param array<string, mixed> $data target_uuid, line_ids
     * @return array<string, mixed> de bronbestelling
     */
    public function moveLines(array $device, array $staff, string $uuid, array $data): array
    {
        $this->requirePermission($staff, Permission::ORDERS_CREATE);
        $source = $this->orderAtDevice($device, $uuid);
        $in = new Input($data);
        $target = $this->orderAtDevice($device, (string) $in->string('target_uuid', true, 36));
        $lineIds = array_values(array_unique(array_map('intval', array_filter($in->list('line_ids', true, 200) ?? [], 'is_int'))));
        $in->validate();
        if ($lineIds === []) {
            throw ValidationException::field('line_ids', 'Kies minstens één regel.');
        }
        if ($target['id'] === $source['id']) {
            throw ValidationException::field('target_uuid', 'Kies een andere rekening.');
        }
        if ($target['service_mode'] !== $source['service_mode']) {
            throw HttpException::conflict('mode_mismatch', 'Een meeneembestelling en een bestelling ter plaatse kunnen niet gemengd worden (andere prijs en btw).');
        }
        $org = $device['organization_id'];
        $this->db->transaction(function () use ($org, $device, $staff, $source, $target, $lineIds): void {
            foreach ($source['id'] < $target['id'] ? [$source['id'], $target['id']] : [$target['id'], $source['id']] as $id) {
                $o = $this->orders->findOrder($org, $id, true);
                if ($o === null || $o['status'] !== 'open') {
                    throw HttpException::conflict('order_closed', 'Een van beide rekeningen is intussen afgesloten.');
                }
            }
            $this->checkMovableLines($org, $source['id'], $lineIds);
            $this->orders->moveLines($org, $lineIds, $target['id']);
            $payload = ['from_order' => $source['order_number'], 'into_order' => $target['order_number'], 'lines' => count($lineIds)];
            $this->orders->event($org, $device['location_id'], 'order.lines_moved', $source['id'], null, null, $staff['id'], $device['id'], $payload);
            $this->orders->event($org, $device['location_id'], 'order.lines_moved_in', $target['id'], null, null, $staff['id'], $device['id'], $payload);
            $this->audit->record($org, 'order.lines_moved', $device['location_id'], $staff['id'], $device['id'], 'order', $target['id'], $payload);
        });

        return $this->orders->orderView($org, $source['id']);
    }

    /** @param list<int> $lineIds */
    private function checkMovableLines(int $org, int $orderId, array $lineIds): void
    {
        if ($lineIds === []) {
            return;
        }
        $active = $this->orders->activeLineIds($org, $orderId);
        if (array_diff($lineIds, $active) !== []) {
            throw ValidationException::field('line_ids', 'Onbekende of geannuleerde regel.');
        }
        if (array_sum($this->orders->paidQuantities($org, $lineIds)) > 0) {
            throw HttpException::conflict('line_paid', 'Een (deels) afgerekende regel kan niet verplaatst worden.');
        }
    }

    /**
     * Delen die een tafel mag hebben: zoveel als er stoelen zijn, minstens 2 en hoogstens 4.
     *
     * @return list<string>
     */
    private function allowedParts(array $device, int $tableId): array
    {
        $seats = (int) $this->db->query('SELECT seats FROM POS_tables WHERE organization_id = ? AND id = ?', [$device['organization_id'], $tableId])->fetchColumn();

        return array_slice(self::PARTS, 0, min(4, max(2, $seats)));
    }

    /**
     * Tafels samenvoegen zonder af te rekenen: alle regels van de bronbestelling (bv. tafel 3) gaan
     * naar deze bestelling (bv. tafel 2). De bron krijgt status 'merged'; de tafel komt vrij.
     * Ook al (deels) betaalde regels verhuizen mee: wat betaald is, blijft betaald.
     *
     * @return array<string, mixed> de doelbestelling
     */
    public function mergeOrder(array $device, array $staff, string $targetUuid, string $sourceUuid): array
    {
        $this->requirePermission($staff, Permission::ORDERS_CREATE);
        $target = $this->orderAtDevice($device, $targetUuid);
        $source = $this->orderAtDevice($device, $sourceUuid);
        $org = $device['organization_id'];
        if ($target['id'] === $source['id']) {
            throw ValidationException::field('source_uuid', 'Kies een andere bestelling.');
        }
        if ($target['service_mode'] !== $source['service_mode']) {
            throw HttpException::conflict('mode_mismatch', 'Een meeneembestelling en een bestelling ter plaatse kunnen niet samengevoegd worden (andere prijs en btw).');
        }

        $this->db->transaction(function () use ($org, $device, $staff, $target, $source): void {
            // Vaste volgorde van vergrendelen: geen deadlock als twee toestellen tegelijk samenvoegen.
            $locked = [];
            foreach ($target['id'] < $source['id'] ? [$target['id'], $source['id']] : [$source['id'], $target['id']] as $id) {
                $locked[$id] = $this->orders->findOrder($org, $id, true);
            }
            if ($locked[$target['id']]['status'] !== 'open' || $locked[$source['id']]['status'] !== 'open') {
                throw HttpException::conflict('order_closed', 'Een van beide bestellingen is intussen afgesloten.');
            }
            $covers = $target['covers'] !== null || $source['covers'] !== null ? min(99, (int) $target['covers'] + (int) $source['covers']) : null;
            $moved = $this->orders->mergeInto($org, $source['id'], $target['id'], $covers);
            $payload = ['from_order' => $source['order_number'], 'from_table' => $source['table_id'], 'into_order' => $target['order_number'], 'into_table' => $target['table_id'], 'lines' => $moved];
            $this->orders->event($org, $device['location_id'], 'order.merged', $source['id'], null, null, $staff['id'], $device['id'], $payload);
            $this->orders->event($org, $device['location_id'], 'order.merged_in', $target['id'], null, null, $staff['id'], $device['id'], $payload);
            $this->audit->record($org, 'order.merged', $device['location_id'], $staff['id'], $device['id'], 'order', $target['id'], $payload);
        });

        return $this->orders->orderView($org, $target['id']);
    }

    /**
     * Status van een verzending: in_progress/ready (keuken, kds.bump) of served (bediening).
     */
    public function setSendStatus(array $device, array $staff, int $sendId, string $status): void
    {
        $allowed = ['new', 'in_progress', 'ready', 'served'];
        if (!in_array($status, $allowed, true)) {
            throw ValidationException::field('status', 'Ongeldige status.');
        }
        $needed = $status === 'served' ? [Permission::ORDERS_CREATE, Permission::KDS_BUMP] : [Permission::KDS_BUMP];
        if (array_intersect($needed, $staff['permissions']) === []) {
            throw HttpException::forbidden('Je mag de status van deze bestelling niet wijzigen.');
        }
        $org = $device['organization_id'];
        $send = $this->orders->findSend($org, $sendId);
        if ($send === null || (int) $send['location_id'] !== $device['location_id']) {
            throw HttpException::notFound();
        }
        if ($send['order_status'] !== 'open') {
            throw HttpException::conflict('order_closed', 'Deze bestelling is al afgesloten.');
        }
        if ($send['status'] === $status) {
            return;
        }
        $this->db->transaction(function () use ($org, $device, $staff, $send, $sendId, $status): void {
            $this->orders->setSendStatus($org, $sendId, $status, $staff['id']);
            $this->orders->event($org, $device['location_id'], 'send.status', (int) $send['order_id'], $sendId, null, $staff['id'], $device['id'], ['from' => $send['status'], 'to' => $status]);
        });
    }

    // ---------------------------------------------------------------- hulpfuncties

    /** @param array<string, mixed> $data */
    private function reason(array $data): string
    {
        $in = new Input($data);
        $reason = $in->string('reason', true, 120, 3);
        $in->validate();

        return (string) $reason;
    }

    /** @param array<string, mixed> $data */
    private function approver(array $device, array $staff, array $data): int
    {
        return $this->approval->approve($device, $staff, $data, Permission::ORDERS_VOID, 'annuleren');
    }

    /** @return array<string, mixed> */
    private function orderAtDevice(array $device, string $uuid): array
    {
        if (!Uuid::isValid($uuid)) {
            throw HttpException::notFound();
        }
        $order = $this->orders->findOrderByUuid($device['organization_id'], Uuid::toBinary($uuid));
        if ($order === null || $order['location_id'] !== $device['location_id']) {
            throw HttpException::notFound();
        }

        return $order;
    }

    private function tableIsUsable(array $device, int $tableId): bool
    {
        return $this->db->query(
            'SELECT 1 FROM POS_tables t JOIN POS_floor_areas a ON a.organization_id = t.organization_id AND a.id = t.floor_area_id AND a.is_active = 1
              WHERE t.organization_id = ? AND t.location_id = ? AND t.id = ? AND t.is_active = 1',
            [$device['organization_id'], $device['location_id'], $tableId],
        )->fetchColumn() !== false;
    }

    /** @return array<string, mixed> */
    private function location(array $device): array
    {
        $location = $this->organizations->findLocation($device['organization_id'], $device['location_id']);
        if ($location === null) {
            throw HttpException::notFound();
        }

        return $location;
    }

    private function requirePermission(array $staff, string $permission): void
    {
        if (!in_array($permission, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht om te bestellen op dit toestel.');
        }
    }
}
