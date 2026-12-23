<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Clock\ClockInterface;
use App\Core\Database\Database;
use App\Modules\Club\ClubRepository;
use DateTimeZone;

/**
 * Catalogus zoals een kassatoestel hem nodig heeft: alleen actieve items, effectieve prijzen
 * voor de vestiging van het toestel, uitverkocht-status en de btw-tarieven van vandaag.
 *
 * ETag = organisatie + catalogusversie + vestiging + Belgische kalenderdatum (btw kan per dag
 * wijzigen). Een toestel dat niets nieuws heeft, krijgt "304 Not Modified" na één kleine query.
 */
final class DeviceCatalog
{
    public function __construct(
        private CatalogRepository $catalog,
        private TaxRateRepository $taxRates,
        private ClockInterface $clock,
        private ClubRepository $club,
        private Database $db,
        private \App\Modules\Organization\Features $features,
        private MenuService $menus,
    ) {
    }

    public function etag(int $organizationId, int $locationId): string
    {
        return '"cat-' . substr(hash('sha256', implode('|', [
            $organizationId, $this->catalog->version($organizationId), $locationId, $this->today()->format('Y-m-d'),
        ])), 0, 32) . '"';
    }

    /** @return array<string, mixed> */
    public function build(int $organizationId, int $locationId): array
    {
        $full = $this->catalog->full($organizationId);
        // Sprint 9: actief evenement (eigen prijzen, producten "alleen tijdens evenementen").
        $event = $this->club->activeEvent($organizationId, $locationId);
        $eventPrices = [];
        if ($event !== null) {
            foreach ($this->db->query('SELECT variant_id, price_cents FROM POS_event_prices WHERE organization_id = ? AND event_id = ?', [$organizationId, $event['id']])->fetchAll() as $r) {
                $eventPrices[(int) $r['variant_id']] = $r['price_cents'] !== null ? (int) $r['price_cents'] : null;
            }
        }

        $categories = array_values(array_filter($full['categories'], static fn (array $c): bool => $c['is_active']));
        $activeCategoryIds = array_column($categories, 'id');
        // Subcategorie onder een inactieve hoofdcategorie is ook niet zichtbaar.
        $categories = array_values(array_filter($categories, static fn (array $c): bool => $c['parent_id'] === null || in_array($c['parent_id'], $activeCategoryIds, true)));
        $visibleCategoryIds = array_column($categories, 'id');

        $groups = [];
        foreach ($full['modifier_groups'] as $g) {
            if (!$g['is_active']) {
                continue;
            }
            $g['modifiers'] = array_values(array_map(
                static fn (array $m): array => ['id' => $m['id'], 'name' => $m['name'], 'price_delta_cents' => $m['price_delta_cents'], 'allergens' => $m['allergens']],
                array_filter($g['modifiers'], static fn (array $m): bool => $m['status'] === 'active'),
            ));
            if ($g['modifiers'] !== []) {
                unset($g['is_active'], $g['sort_order']);
                $groups[$g['id']] = $g;
            }
        }

        $products = [];
        $features = $this->features->get($organizationId);
        foreach ($full['products'] as $p) {
            // Sprint 13: uitgeschakelde functies: geen drankkaarten of lidgeld aan de kassa.
            if ((!$features['tokens'] && !empty($p['is_token_card'])) || (!$features['members'] && !empty($p['is_membership']))) {
                continue;
            }
            if ($p['status'] !== 'active' || !in_array($p['category_id'], $visibleCategoryIds, true)) {
                continue;
            }
            $variants = [];
            foreach ($p['variants'] as $v) {
                if ($v['status'] !== 'active' || ($p['only_in_events'] && !array_key_exists($v['id'], $eventPrices))) {
                    continue;
                }
                $override = null;
                $available = true;
                foreach ($v['location_settings'] as $s) {
                    if ($s['location_id'] === $locationId) {
                        $override = $s['price_cents'];
                        $available = $s['is_available'];
                    }
                }
                $price = $override ?? $v['price_cents'];
                $eventPrice = $eventPrices[$v['id']] ?? null;
                $variants[] = [
                    'id' => $v['id'],
                    'name' => $v['name'],
                    'price_cents' => $eventPrice ?? $price,
                    // Een afwijkende vestigingsprijs geldt ook voor meenemen, tenzij er een aparte meeneemprijs is.
                    'take_away_price_cents' => $eventPrice ?? ($v['take_away_price_cents'] ?? $price),
                    'plu' => $v['plu'],
                    'is_available' => $available,
                    'is_event_price' => $eventPrice !== null,
                    'member_price_cents' => $eventPrice === null ? ($v['member_price_cents'] ?? null) : null,
                    'token_count' => $p['is_token_card'] ? null : ($v['token_count'] ?? null),
                    // Sprint 23: waarborg die de kassa mee op de rekening zet.
                    'deposit' => ($v['deposit_variant_id'] ?? null) !== null ? ['variant_id' => (int) $v['deposit_variant_id'], 'quantity' => (int) $v['deposit_qty']] : null,
                ];
            }
            if ($variants === []) {
                continue;
            }
            $products[] = [
                'id' => $p['id'],
                'category_id' => $p['category_id'],
                'production_area_id' => $p['production_area_id'],
                'name' => $p['name'],
                'button_label' => $p['button_label'] ?? $p['name'],
                'color' => $p['color'],
                'tax_label_eat_in' => $p['tax_label_eat_in'],
                'tax_label_take_away' => $p['tax_label_take_away'],
                'variants' => $variants,
                'modifier_group_ids' => array_values(array_filter($p['modifier_group_ids'], static fn (int $id): bool => isset($groups[$id]))),
                'allergens' => $p['allergens'],
                'is_token_card' => $p['is_token_card'],
                'is_membership' => $p['is_membership'] ?? false,
                'description' => $p['description'] ?? null,
                'on_qr_menu' => $p['on_qr_menu'] ?? true,
                'is_deposit' => $p['is_deposit'] ?? false,
                // Sprint 25: kiosk.
                'on_kiosk' => $p['on_kiosk'] ?? false,
                'contains_alcohol' => $p['contains_alcohol'] ?? false,
            ];
        }
        // Sprint 23: een koppeling naar een waarborg die hier niet te koop is (verborgen,
        // gearchiveerd of in een verborgen categorie) valt weg.
        $depositVariants = [];
        foreach ($products as $p) {
            if ($p['is_deposit']) {
                foreach ($p['variants'] as $v) {
                    $depositVariants[$v['id']] = true;
                }
            }
        }
        foreach ($products as $i => $p) {
            foreach ($p['variants'] as $j => $v) {
                if ($v['deposit'] !== null && !isset($depositVariants[$v['deposit']['variant_id']])) {
                    $products[$i]['variants'][$j]['deposit'] = null;
                }
            }
        }

        return [
            'version' => $this->catalog->version($organizationId),
            'date' => $this->today()->format('Y-m-d'),
            'tax_rates' => array_map(static fn (array $r): int => $r['rate_basis_points'], $this->taxRates->ratesOn($this->today())),
            'areas' => array_values(array_map(static fn (array $a): array => ['id' => $a['id'], 'name' => $a['name']], array_filter($full['areas'], static fn (array $a): bool => $a['is_active']))),
            'categories' => array_map(static fn (array $c): array => ['id' => $c['id'], 'parent_id' => $c['parent_id'], 'name' => $c['name'], 'color' => $c['color']], $categories),
            'products' => $products,
            'modifier_groups' => array_values($groups),
            // Sprint 26: menu's met een eigen prijs.
            'menus' => $this->menus->forDevice($organizationId, $products, $visibleCategoryIds),
            'allergens' => Allergen::catalog(),
            'event' => $event,
            'token_value_cents' => $this->club->tokenValue($organizationId, $locationId),
            'member_prices' => $this->club->memberPricesEnabled($organizationId),
            // Sprint 12: ledenbeheer op de kassa.
            'members' => $this->memberSettings($organizationId),
            'features' => $features,
        ];
    }

    /** @return array{required: bool, digital: bool} */
    private function memberSettings(int $org): array
    {
        $r = $this->db->query('SELECT members_required, member_digital_tokens, feature_members, feature_tokens FROM POS_organizations WHERE id = ?', [$org])->fetch();
        $on = (bool) ($r['feature_members'] ?? false);

        return ['enabled' => $on, 'required' => $on && (bool) ($r['members_required'] ?? false), 'digital' => $on && (bool) ($r['feature_tokens'] ?? false) && (bool) ($r['member_digital_tokens'] ?? false)];
    }

    private function today(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('Europe/Brussels'));
    }
}
