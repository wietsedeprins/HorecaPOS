<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Organization\OrganizationSettings;

/**
 * Use cases voor catalogusbeheer: validatie, autorisatie, audit en catalogusversie.
 * Bedragen zijn altijd gehele eurocenten, inclusief btw.
 */
final class CatalogService
{
    public const MAX_PRICE_CENTS = 100_000_000;
    private const DEFAULT_COLOR = '#14532D';

    public function __construct(
        private Database $db,
        private \App\Modules\Organization\Features $features,
        private \App\Core\Clock\ClockInterface $clock,
        private CatalogRepository $catalog,
        private OrganizationRepository $organizations,
        private Authorizer $authz,
        private AuditLogger $audit,
        private OrganizationSettings $settings,
        private ProductImages $images,
    ) {
    }

    /** @return array<string, mixed> */
    public function adminView(AuthContext $ctx): array
    {
        if (!$ctx->can(Permission::CATALOG_MANAGE) && !$ctx->can(Permission::CATALOG_AVAILABILITY)) {
            throw HttpException::forbidden('Je hebt geen toegang tot de catalogus.');
        }

        return $this->catalog->full($ctx->organizationId) + [
            'version' => $this->catalog->version($ctx->organizationId),
            'allergens' => Allergen::catalog(),
            'tax_labels' => Vat::LABELS,
            'vat_exempt' => $this->settings->isExempt($ctx->organizationId),
            'member_prices' => (bool) $this->db->query('SELECT member_prices_enabled FROM POS_organizations WHERE id = ?', [$ctx->organizationId])->fetchColumn(),
            'features' => $this->features->get($ctx->organizationId),
            'image_versions' => (object) $this->images->versions($ctx->organizationId), // Sprint 25
        ];
    }

    // ---------------------------------------------------------------- afdelingen

    /** @param array<string, mixed> $data */
    public function saveArea(AuthContext $ctx, ?int $id, array $data): int
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $in = new Input($data);
        $name = (string) $in->string('name', true, 50);
        $sort = $in->int('sort_order', false, 0, 65535) ?? 0;
        $active = $this->bool($in, $data, 'is_active', true);
        $in->validate();
        if ($id !== null && $this->catalog->findArea($ctx->organizationId, $id) === null) {
            throw HttpException::notFound();
        }
        if ($this->catalog->areaNameTaken($ctx->organizationId, $name, $id)) {
            throw ValidationException::field('name', 'Deze afdeling bestaat al.');
        }

        return $this->mutate($ctx, function () use ($ctx, $id, $name, $sort, $active): int {
            if ($id === null) {
                $id = $this->catalog->createArea($ctx->organizationId, $name, $sort);
                $this->audit->record($ctx->organizationId, 'catalog.area.created', null, $ctx->userId, null, 'production_area', $id, ['name' => $name]);
            } else {
                $this->catalog->updateArea($ctx->organizationId, $id, $name, $sort, $active);
                $this->audit->record($ctx->organizationId, 'catalog.area.updated', null, $ctx->userId, null, 'production_area', $id, ['name' => $name, 'active' => $active]);
            }

            return $id;
        });
    }

    // ---------------------------------------------------------------- categorieën

    /** @param array<string, mixed> $data */
    public function saveCategory(AuthContext $ctx, ?int $id, array $data): int
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $in = new Input($data);
        $name = (string) $in->string('name', true, 60);
        $parentId = $in->int('parent_id', false, 1);
        $color = $this->color($in, 'color') ?? self::DEFAULT_COLOR;
        $sort = $in->int('sort_order', false, 0, 65535) ?? 0;
        $active = $this->bool($in, $data, 'is_active', true);
        $in->validate();

        if ($id !== null && $this->catalog->findCategory($ctx->organizationId, $id) === null) {
            throw HttpException::notFound();
        }
        if ($parentId !== null) {
            $parent = $this->catalog->findCategory($ctx->organizationId, $parentId);
            if ($parent === null) {
                throw ValidationException::field('parent_id', 'Onbekende hoofdcategorie.');
            }
            if ($parentId === $id) {
                throw ValidationException::field('parent_id', 'Een categorie kan niet haar eigen hoofdcategorie zijn.');
            }
            if ($parent['parent_id'] !== null) {
                throw ValidationException::field('parent_id', 'Maximaal één niveau subcategorieën.');
            }
            if ($id !== null && $this->catalog->categoryHasChildren($ctx->organizationId, $id)) {
                throw ValidationException::field('parent_id', 'Deze categorie heeft zelf subcategorieën.');
            }
        }

        return $this->mutate($ctx, function () use ($ctx, $id, $parentId, $name, $color, $sort, $active): int {
            if ($id === null) {
                $id = $this->catalog->createCategory($ctx->organizationId, $parentId, $name, $color, $sort);
                $this->audit->record($ctx->organizationId, 'catalog.category.created', null, $ctx->userId, null, 'category', $id, ['name' => $name]);
            } else {
                $this->catalog->updateCategory($ctx->organizationId, $id, $parentId, $name, $color, $sort, $active);
                $this->audit->record($ctx->organizationId, 'catalog.category.updated', null, $ctx->userId, null, 'category', $id, ['name' => $name, 'active' => $active]);
            }

            return $id;
        });
    }

    // ---------------------------------------------------------------- producten

    /**
     * Product aanmaken of volledig vervangen (incl. varianten, extra-groepen, allergenen).
     * Varianten met id worden bijgewerkt, zonder id toegevoegd; ontbrekende worden gearchiveerd.
     *
     * @param array<string, mixed> $data
     */
    public function saveProduct(AuthContext $ctx, ?int $id, array $data): int
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $existing = null;
        if ($id !== null) {
            $existing = $this->catalog->findProduct($ctx->organizationId, $id);
            if ($existing === null) {
                throw HttpException::notFound();
            }
        }
        $product = $this->validateProduct($ctx->organizationId, $data, $id);

        return $this->mutate($ctx, function () use ($ctx, $id, $product): int {
            $org = $ctx->organizationId;
            $isNew = $id === null;
            if ($isNew) {
                $id = $this->catalog->createProduct($org, $product);
            } else {
                $this->catalog->updateProduct($org, $id, $product);
            }

            $current = $isNew ? [] : $this->catalog->variantsOfProduct($org, $id);
            $kept = [];
            $priceChanges = [];
            foreach ($product['variants'] as $i => $variant) {
                if ($variant['id'] !== null) {
                    $before = $current[$variant['id']];
                    $this->catalog->updateVariant($org, $variant['id'], $variant, $i);
                    $kept[] = $variant['id'];
                    if ((int) $before['price_cents'] !== $variant['price_cents']
                        || ($before['take_away_price_cents'] !== null ? (int) $before['take_away_price_cents'] : null) !== $variant['take_away_price_cents']) {
                        $priceChanges[] = [
                            'variant_id' => $variant['id'],
                            'old' => (int) $before['price_cents'], 'new' => $variant['price_cents'],
                            'old_take_away' => $before['take_away_price_cents'] !== null ? (int) $before['take_away_price_cents'] : null,
                            'new_take_away' => $variant['take_away_price_cents'],
                        ];
                    }
                } else {
                    $kept[] = $this->catalog->createVariant($org, $id, $variant, $i);
                }
            }
            foreach ($current as $variantId => $variant) {
                if (!in_array($variantId, $kept, true) && $variant['status'] === 'active') {
                    $this->catalog->archiveVariant($org, $variantId);
                }
            }
            $this->catalog->setProductModifierGroups($org, $id, $product['modifier_group_ids']);
            $this->catalog->setProductAllergens($org, $id, $product['allergens']);

            $this->audit->record($org, $isNew ? 'catalog.product.created' : 'catalog.product.updated', null, $ctx->userId, null, 'product', $id, [
                'name' => $product['name'],
                'variants' => count($product['variants']),
                'tax_eat_in' => $product['tax_label_eat_in'],
                'tax_take_away' => $product['tax_label_take_away'],
            ]);
            foreach ($priceChanges as $change) {
                $this->audit->record($org, 'catalog.price.changed', null, $ctx->userId, null, 'variant', $change['variant_id'], $change);
            }

            return $id;
        });
    }

    public function setProductStatus(AuthContext $ctx, int $id, string $status): void
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        if ($this->catalog->findProduct($ctx->organizationId, $id) === null) {
            throw HttpException::notFound();
        }
        $this->mutate($ctx, function () use ($ctx, $id, $status): int {
            $this->catalog->setProductStatus($ctx->organizationId, $id, $status);
            $this->audit->record($ctx->organizationId, $status === 'archived' ? 'catalog.product.archived' : 'catalog.product.restored', null, $ctx->userId, null, 'product', $id);

            return $id;
        });
    }

    // ---------------------------------------------------------------- extra's

    /** @param array<string, mixed> $data */
    public function saveModifierGroup(AuthContext $ctx, ?int $id, array $data): int
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        if ($id !== null && $this->catalog->findModifierGroup($ctx->organizationId, $id) === null) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $group = [
            'name' => (string) $in->string('name', true, 60),
            'prompt' => $in->string('prompt', false, 60),
            'min_select' => $in->int('min_select', false, 0, 20) ?? 0,
            'max_select' => $in->int('max_select', false, 1, 20) ?? 1,
            'sort_order' => $in->int('sort_order', false, 0, 65535) ?? 0,
            'is_active' => $this->bool($in, $data, 'is_active', true),
        ];
        $rawModifiers = $in->list('modifiers', true, 50) ?? [];
        $in->validate();
        if ($group['max_select'] < $group['min_select']) {
            throw ValidationException::field('max_select', 'Maximum moet minstens gelijk zijn aan het minimum.');
        }
        $current = $id !== null ? $this->catalog->modifiersOfGroup($ctx->organizationId, $id) : [];
        $modifiers = [];
        foreach ($rawModifiers as $i => $raw) {
            $m = new Input(is_array($raw) ? $raw : []);
            $modifierId = $m->int('id', false, 1);
            $modifier = [
                'id' => $modifierId,
                'name' => (string) $m->string('name', true, 60),
                'price_delta_cents' => $m->int('price_delta_cents', false, 0, self::MAX_PRICE_CENTS) ?? 0,
                'allergens' => $this->allergens($m, is_array($raw) ? $raw : [], 'allergens'),
            ];
            $this->validateNested($m, "modifiers.$i");
            if ($modifierId !== null && !isset($current[$modifierId])) {
                throw ValidationException::field("modifiers.$i.id", 'Onbekende keuze voor deze groep.');
            }
            $modifiers[] = $modifier;
        }
        if ($modifiers === []) {
            throw ValidationException::field('modifiers', 'Minstens één keuze.');
        }
        if ($group['min_select'] > count($modifiers)) {
            throw ValidationException::field('min_select', 'Er zijn minder keuzes dan het verplichte minimum.');
        }

        return $this->mutate($ctx, function () use ($ctx, $id, $group, $modifiers, $current): int {
            $org = $ctx->organizationId;
            $isNew = $id === null;
            if ($isNew) {
                $id = $this->catalog->createModifierGroup($org, $group);
            } else {
                $this->catalog->updateModifierGroup($org, $id, $group);
            }
            $kept = [];
            foreach ($modifiers as $i => $m) {
                if ($m['id'] !== null) {
                    $this->catalog->updateModifier($org, $m['id'], $m['name'], $m['price_delta_cents'], $i);
                    $modifierId = $m['id'];
                } else {
                    $modifierId = $this->catalog->createModifier($org, $id, $m['name'], $m['price_delta_cents'], $i);
                }
                $kept[] = $modifierId;
                $this->catalog->setModifierAllergens($org, $modifierId, $m['allergens']);
            }
            foreach ($current as $modifierId => $m) {
                if (!in_array($modifierId, $kept, true) && $m['status'] === 'active') {
                    $this->catalog->archiveModifier($org, $modifierId);
                }
            }
            $this->audit->record($org, $isNew ? 'catalog.modifier_group.created' : 'catalog.modifier_group.updated', null, $ctx->userId, null, 'modifier_group', $id, [
                'name' => $group['name'], 'modifiers' => count($modifiers),
            ]);

            return $id;
        });
    }

    // ---------------------------------------------------------------- per vestiging

    /**
     * Prijs per vestiging (catalog.manage) en/of uitverkocht (catalog.availability).
     *
     * @param array<string, mixed> $data
     */
    public function saveLocationSetting(AuthContext $ctx, int $variantId, int $locationId, array $data): void
    {
        $variant = $this->catalog->findVariant($ctx->organizationId, $variantId);
        if ($variant === null || $this->organizations->findLocation($ctx->organizationId, $locationId) === null) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $changesPrice = array_key_exists('price_cents', $data);
        $price = $in->int('price_cents', false, 0, self::MAX_PRICE_CENTS);
        $changesAvailability = array_key_exists('is_available', $data);
        $available = $this->bool($in, $data, 'is_available', true);
        $in->validate();
        if (!$changesPrice && !$changesAvailability) {
            throw ValidationException::field('is_available', 'Niets te wijzigen.');
        }
        if ($changesPrice) {
            $this->authz->require($ctx, Permission::CATALOG_MANAGE, $locationId);
        }
        if ($changesAvailability) {
            $this->authz->require($ctx, Permission::CATALOG_AVAILABILITY, $locationId);
        }
        $this->applyLocationSetting($ctx->organizationId, $variant, $locationId, $changesPrice, $price, $changesAvailability, $available, $ctx->userId, null);
    }

    /** Uitverkocht aan/uit door een medewerker op een kassatoestel. */
    public function setAvailabilityFromDevice(array $device, array $staff, int $variantId, bool $available): void
    {
        if (!in_array(Permission::CATALOG_AVAILABILITY, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je mag producten niet uitverkocht zetten.');
        }
        $variant = $this->catalog->findVariant($device['organization_id'], $variantId);
        if ($variant === null) {
            throw HttpException::notFound();
        }
        $this->applyLocationSetting($device['organization_id'], $variant, $device['location_id'], false, null, true, $available, $staff['id'], $device['id']);
    }

    /** @param array<string, mixed> $variant */
    private function applyLocationSetting(int $org, array $variant, int $locationId, bool $changesPrice, ?int $price, bool $changesAvailability, bool $available, int $userId, ?int $deviceId): void
    {
        $this->db->transaction(function () use ($org, $variant, $locationId, $changesPrice, $price, $changesAvailability, $available, $userId, $deviceId): void {
            $current = $this->catalog->locationSetting((int) $variant['id'], $locationId) ?? ['price_cents' => null, 'is_available' => true];
            $newPrice = $changesPrice ? $price : $current['price_cents'];
            $newAvailable = $changesAvailability ? $available : $current['is_available'];
            $this->catalog->saveLocationSetting($org, (int) $variant['id'], $locationId, $newPrice, $newAvailable, $userId);
            $this->catalog->bumpVersion($org);
            if ($changesPrice && $newPrice !== $current['price_cents']) {
                $this->audit->record($org, 'catalog.price.changed', $locationId, $userId, $deviceId, 'variant', (int) $variant['id'], [
                    'location_override' => true, 'old' => $current['price_cents'], 'new' => $newPrice,
                ]);
            }
            if ($changesAvailability && $newAvailable !== $current['is_available']) {
                $this->audit->record($org, 'catalog.availability.changed', $locationId, $userId, $deviceId, 'variant', (int) $variant['id'], [
                    'available' => $newAvailable, 'product' => $variant['product_name'],
                ]);
            }
        });
    }

    // ---------------------------------------------------------------- validatie

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function validateProduct(int $org, array $data, ?int $productId): array
    {
        $in = new Input($data);
        $exempt = $this->settings->isExempt($org);
        $p = [
            'category_id' => $in->int('category_id', true, 1),
            'production_area_id' => $in->int('production_area_id', false, 1),
            'name' => (string) $in->string('name', true, 100),
            'button_label' => $in->string('button_label', false, 30),
            'description' => $in->string('description', false, 500),
            // Niet btw-plichtig: altijd D (0 %), wat er ook gestuurd wordt.
            'tax_label_eat_in' => $exempt ? 'D' : $in->oneOf('tax_label_eat_in', Vat::LABELS, true),
            'tax_label_take_away' => $exempt ? 'D' : $in->oneOf('tax_label_take_away', Vat::LABELS, true),
            'color' => $this->color($in, 'color'),
            'sort_order' => $in->int('sort_order', false, 0, 65535) ?? 0,
            // Sprint 9: drankkaart (voorverkoop) en alleen tijdens evenementen.
            'is_token_card' => $this->bool($in, $data, 'is_token_card', false),
            'only_in_events' => $this->bool($in, $data, 'only_in_events', false),
            // Sprint 12 (Q5): lidgeld verlengt het lidmaatschap van het gekozen lid.
            'is_membership' => $this->bool($in, $data, 'is_membership', false),
            // Sprint 14: zichtbaar op het QR-menu voor gasten.
            'on_qr_menu' => $this->bool($in, $data, 'on_qr_menu', true),
            // Sprint 23: waarborgartikel (beker, fles, bak): geld dat binnenkomt maar geen omzet is.
            'is_deposit' => $this->bool($in, $data, 'is_deposit', false),
            // Sprint 25: op de kiosk (standaard uit) en bevat alcohol (dan nooit op de kiosk).
            'on_kiosk' => $this->bool($in, $data, 'on_kiosk', false),
            'contains_alcohol' => $this->bool($in, $data, 'contains_alcohol', false),
        ];
        $rawVariants = $in->list('variants', true, 20) ?? [];
        $groupIds = $in->list('modifier_group_ids', false, 20) ?? [];
        $p['allergens'] = $this->allergens($in, $data, 'allergens');
        $in->validate();

        if ($p['is_membership'] && $p['is_token_card']) {
            throw ValidationException::field('is_membership', 'Een product is lidgeld of een drankkaart, niet allebei.');
        }
        if ($p['is_deposit']) {
            if ($p['is_membership'] || $p['is_token_card'] || $p['only_in_events']) {
                throw ValidationException::field('is_deposit', 'Een waarborg is geen lidgeld, drankkaart of evenementproduct.');
            }
            // Geen bon naar keuken of bar, niet op het QR-menu (komt daar automatisch mee) en
            // buiten de btw (aparte vermelding van een waarborg op herbruikbare verpakking): label D.
            $p['production_area_id'] = null;
            $p['on_qr_menu'] = false;
            $p['on_kiosk'] = false;
            $p['tax_label_eat_in'] = 'D';
            $p['tax_label_take_away'] = 'D';
        } elseif ($productId !== null && $this->catalog->depositInUse($org, $productId)) {
            throw ValidationException::field('is_deposit', 'Dit waarborgartikel hoort bij andere producten of heeft al bewegingen; maak eerst die koppelingen los.');
        }
        if ($p['on_kiosk'] && $p['contains_alcohol']) {
            // Geen leeftijdscontrole aan een kiosk: alcohol alleen aan de kassa of de toog.
            throw ValidationException::field('on_kiosk', 'Een product met alcohol kan niet op de kiosk.');
        }
        if ($p['on_kiosk'] && ($p['is_membership'] || $p['is_token_card'])) {
            throw ValidationException::field('on_kiosk', 'Lidgeld en drankkaarten verkoop je aan de kassa, niet op de kiosk.');
        }
        if ($this->catalog->findCategory($org, (int) $p['category_id']) === null) {
            throw ValidationException::field('category_id', 'Onbekende categorie.');
        }
        if ($p['production_area_id'] !== null && $this->catalog->findArea($org, $p['production_area_id']) === null) {
            throw ValidationException::field('production_area_id', 'Onbekende afdeling.');
        }
        $p['modifier_group_ids'] = [];
        foreach ($groupIds as $i => $groupId) {
            if (!is_int($groupId) || $this->catalog->findModifierGroup($org, $groupId) === null) {
                throw ValidationException::field("modifier_group_ids.$i", 'Onbekende extra-groep.');
            }
            $p['modifier_group_ids'][] = $groupId;
        }
        $p['modifier_group_ids'] = array_values(array_unique($p['modifier_group_ids']));

        if ($rawVariants === []) {
            throw ValidationException::field('variants', 'Minstens één variant met prijs.');
        }
        $existing = $productId !== null ? $this->catalog->variantsOfProduct($org, $productId) : [];
        $plus = [];
        $p['variants'] = [];
        foreach ($rawVariants as $i => $raw) {
            $v = new Input(is_array($raw) ? $raw : []);
            $variant = [
                'id' => $v->int('id', false, 1),
                'name' => $v->string('name', count($rawVariants) > 1, 40),
                'price_cents' => $v->int('price_cents', true, 0, self::MAX_PRICE_CENTS),
                'take_away_price_cents' => $v->int('take_away_price_cents', false, 0, self::MAX_PRICE_CENTS),
                'plu' => $v->string('plu', false, 20),
                'token_count' => $v->int('token_count', false, 1, 1000),
                'member_price_cents' => $v->int('member_price_cents', false, 0, self::MAX_PRICE_CENTS),
                // Sprint 23: waarborg die bij elke verkoop meekomt (bv. 1 × beker).
                'deposit_variant_id' => $v->int('deposit_variant_id', false, 1),
                'deposit_qty' => $v->int('deposit_qty', false, 1, 100),
            ];
            $this->validateNested($v, "variants.$i");
            if ($p['is_deposit']) {
                $variant['token_count'] = null;
                $variant['member_price_cents'] = null;
                $variant['take_away_price_cents'] = null;
                if ($variant['deposit_variant_id'] !== null) {
                    throw ValidationException::field("variants.$i.deposit_variant_id", 'Een waarborg kan zelf geen waarborg meebrengen.');
                }
            }
            if ($variant['deposit_variant_id'] === null) {
                $variant['deposit_qty'] = null;
            } else {
                $variant['deposit_qty'] ??= 1;
                $target = $this->catalog->findVariant($org, $variant['deposit_variant_id']);
                if ($target === null || (int) $target['is_deposit'] !== 1 || $target['status'] !== 'active' || $target['product_status'] !== 'active'
                    || ($productId !== null && (int) $target['product_id'] === $productId)) {
                    throw ValidationException::field("variants.$i.deposit_variant_id", 'Kies een actief waarborgartikel.');
                }
            }
            if ($variant['id'] !== null && !isset($existing[$variant['id']])) {
                throw ValidationException::field("variants.$i.id", 'Variant hoort niet bij dit product.');
            }
            if ($variant['plu'] !== null) {
                if (isset($plus[$variant['plu']]) || $this->catalog->pluTaken($org, $variant['plu'], $variant['id'])) {
                    throw ValidationException::field("variants.$i.plu", 'Deze code is al in gebruik.');
                }
                $plus[$variant['plu']] = true;
            }
            $p['variants'][] = $variant;
        }

        return $p;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array{allergen: string, level: string}>
     */
    private function allergens(Input $in, array $data, string $key): array
    {
        $list = $in->list($key, false, 14) ?? [];
        $out = [];
        foreach ($list as $i => $entry) {
            $code = is_array($entry) ? ($entry['allergen'] ?? null) : null;
            $level = is_array($entry) ? ($entry['level'] ?? 'contains') : null;
            if (!is_string($code) || !Allergen::exists($code) || !in_array($level, Allergen::LEVELS, true)) {
                $in->addError("$key.$i", 'Onbekend allergeen of niveau.');
                continue;
            }
            $out[$code] = ['allergen' => $code, 'level' => $level];
        }

        return array_values($out);
    }

    private function color(Input $in, string $key): ?string
    {
        $color = $in->string($key, false, 7);
        if ($color !== null && !preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            $in->addError($key, 'Kleur als #RRGGBB.');
            return null;
        }

        return $color !== null ? strtoupper($color) : null;
    }

    /** @param array<string, mixed> $data */
    private function bool(Input $in, array $data, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $data)) {
            return $default;
        }
        if (!is_bool($data[$key])) {
            $in->addError($key, 'Moet true of false zijn.');
            return $default;
        }

        return $data[$key];
    }

    private function validateNested(Input $in, string $prefix): void
    {
        try {
            $in->validate();
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors() as $field => $message) {
                $errors["$prefix.$field"] = $message;
            }
            throw new ValidationException($errors);
        }
    }

    /**
     * Voert een wijziging uit in een transactie en verhoogt de catalogusversie.
     *
     * @param callable(): int $fn
     */
    /**
     * Sprint 13 (R3): verwijderen. Nooit gebruikt: echt wissen; anders verbergen (terug te halen).
     *
     * @return string 'deleted' of 'archived'
     */
    public function remove(AuthContext $ctx, string $kind, int $id): string
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $this->requireExists($ctx->organizationId, $kind, $id);
        try {
            $this->catalog->hardDelete($ctx->organizationId, $kind, $id);
            // Sprint 26: vertalingen gaan mee weg (die van varianten en extra's blijven ongebruikt staan).
            $this->db->query('DELETE FROM POS_translations WHERE organization_id = ? AND entity = ? AND entity_id = ?',
                [$ctx->organizationId, ['product' => 'product', 'category' => 'category', 'modifier-group' => 'modifier_group'][$kind] ?? $kind, $id]);
            $this->catalog->bumpVersion($ctx->organizationId);
            $this->audit->record($ctx->organizationId, 'catalog.' . $kind . '.deleted', null, $ctx->userId, null, $kind, $id);

            return 'deleted';
        } catch (\PDOException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }
        $this->mutate($ctx, function () use ($ctx, $kind, $id): int {
            $this->catalog->setArchived($ctx->organizationId, $kind, $id, \App\Core\Clock\SystemClock::toDb($this->clock->now()));
            $this->audit->record($ctx->organizationId, 'catalog.' . $kind . '.archived', null, $ctx->userId, null, $kind, $id);

            return $id;
        });

        return 'archived';
    }

    public function restore(AuthContext $ctx, string $kind, int $id): void
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $this->requireExists($ctx->organizationId, $kind, $id);
        $this->mutate($ctx, function () use ($ctx, $kind, $id): int {
            $this->catalog->setArchived($ctx->organizationId, $kind, $id, null);
            $this->audit->record($ctx->organizationId, 'catalog.' . $kind . '.restored', null, $ctx->userId, null, $kind, $id);

            return $id;
        });
    }

    private function requireExists(int $org, string $kind, int $id): void
    {
        $found = match ($kind) {
            'product' => $this->catalog->findProduct($org, $id),
            'category' => $this->catalog->findCategory($org, $id),
            'modifier-group' => $this->catalog->findModifierGroup($org, $id),
            'area' => $this->catalog->findArea($org, $id),
            default => null,
        };
        if ($found === null) {
            throw HttpException::notFound();
        }
    }

    private function mutate(AuthContext $ctx, callable $fn): int
    {
        return $this->db->transaction(function () use ($ctx, $fn): int {
            $result = $fn();
            $this->catalog->bumpVersion($ctx->organizationId);

            return $result;
        });
    }
}
