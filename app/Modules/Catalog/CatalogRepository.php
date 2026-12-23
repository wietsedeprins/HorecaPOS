<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Database\Database;

/**
 * Alle SQL voor de catalogus. Elke query filtert op organization_id (tenant-isolatie).
 */
final class CatalogRepository
{
    public function __construct(private Database $db)
    {
    }

    // ---------------------------------------------------------------- versie

    public function version(int $organizationId): int
    {
        return (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$organizationId])->fetchColumn();
    }

    public function bumpVersion(int $organizationId): void
    {
        $this->db->query('UPDATE POS_organizations SET catalog_version = catalog_version + 1 WHERE id = ?', [$organizationId]);
    }

    // ---------------------------------------------------------------- afdelingen

    /** @return list<array<string, mixed>> */
    public function areas(int $organizationId): array
    {
        return $this->ints($this->db->query(
            'SELECT id, name, sort_order, is_active, archived_at FROM POS_production_areas WHERE organization_id = ? ORDER BY sort_order, name',
            [$organizationId],
        )->fetchAll(), ['id', 'sort_order'], ['is_active']);
    }

    /** @return array<string, mixed>|null */
    public function findArea(int $organizationId, int $id): ?array
    {
        $row = $this->db->query('SELECT id, name, sort_order, is_active FROM POS_production_areas WHERE organization_id = ? AND id = ?', [$organizationId, $id])->fetch();

        return $row === false ? null : $row;
    }

    public function areaNameTaken(int $organizationId, string $name, ?int $exceptId = null): bool
    {
        return $this->db->query('SELECT 1 FROM POS_production_areas WHERE organization_id = ? AND name = ? AND id <> ?', [$organizationId, $name, $exceptId ?? 0])->fetchColumn() !== false;
    }

    public function createArea(int $organizationId, string $name, int $sortOrder): int
    {
        $this->db->query('INSERT INTO POS_production_areas (organization_id, name, sort_order) VALUES (?, ?, ?)', [$organizationId, $name, $sortOrder]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updateArea(int $organizationId, int $id, string $name, int $sortOrder, bool $active): void
    {
        $this->db->query('UPDATE POS_production_areas SET name = ?, sort_order = ?, is_active = ? WHERE organization_id = ? AND id = ?', [$name, $sortOrder, $active, $organizationId, $id]);
    }

    // ---------------------------------------------------------------- categorieën

    /** @return list<array<string, mixed>> */
    public function categories(int $organizationId): array
    {
        return $this->ints($this->db->query(
            'SELECT id, parent_id, name, color, sort_order, is_active, archived_at FROM POS_categories WHERE organization_id = ? ORDER BY sort_order, name',
            [$organizationId],
        )->fetchAll(), ['id', 'parent_id', 'sort_order'], ['is_active']);
    }

    /** @return array<string, mixed>|null */
    public function findCategory(int $organizationId, int $id): ?array
    {
        $row = $this->db->query('SELECT id, parent_id, name, color, sort_order, is_active FROM POS_categories WHERE organization_id = ? AND id = ?', [$organizationId, $id])->fetch();

        return $row === false ? null : $row;
    }

    public function categoryHasChildren(int $organizationId, int $id): bool
    {
        return $this->db->query('SELECT 1 FROM POS_categories WHERE organization_id = ? AND parent_id = ? LIMIT 1', [$organizationId, $id])->fetchColumn() !== false;
    }

    public function findTopCategoryByName(int $organizationId, string $name): ?int
    {
        $id = $this->db->query('SELECT id FROM POS_categories WHERE organization_id = ? AND parent_id IS NULL AND name = ? ORDER BY id LIMIT 1', [$organizationId, $name])->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function createCategory(int $organizationId, ?int $parentId, string $name, string $color, int $sortOrder): int
    {
        $this->db->query('INSERT INTO POS_categories (organization_id, parent_id, name, color, sort_order) VALUES (?, ?, ?, ?, ?)', [$organizationId, $parentId, $name, $color, $sortOrder]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updateCategory(int $organizationId, int $id, ?int $parentId, string $name, string $color, int $sortOrder, bool $active): void
    {
        $this->db->query(
            'UPDATE POS_categories SET parent_id = ?, name = ?, color = ?, sort_order = ?, is_active = ? WHERE organization_id = ? AND id = ?',
            [$parentId, $name, $color, $sortOrder, $active, $organizationId, $id],
        );
    }

    // ---------------------------------------------------------------- producten

    /** @return array<string, mixed>|null */
    public function findProduct(int $organizationId, int $id): ?array
    {
        $row = $this->db->query(
            'SELECT id, category_id, production_area_id, name, button_label, description, tax_label_eat_in, tax_label_take_away, color, sort_order, status, is_token_card, only_in_events, is_membership, on_qr_menu, is_deposit, on_kiosk, contains_alcohol
               FROM POS_products WHERE organization_id = ? AND id = ?',
            [$organizationId, $id],
        )->fetch();

        return $row === false ? null : $row;
    }

    public function productNameExists(int $organizationId, int $categoryId, string $name): bool
    {
        return $this->db->query("SELECT 1 FROM POS_products WHERE organization_id = ? AND category_id = ? AND name = ? AND status = 'active'", [$organizationId, $categoryId, $name])->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $p */
    public function createProduct(int $organizationId, array $p): int
    {
        $this->db->query(
            'INSERT INTO POS_products (organization_id, category_id, production_area_id, name, button_label, description, tax_label_eat_in, tax_label_take_away, color, sort_order, is_token_card, only_in_events, is_membership, on_qr_menu, is_deposit, on_kiosk, contains_alcohol)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$organizationId, $p['category_id'], $p['production_area_id'], $p['name'], $p['button_label'], $p['description'], $p['tax_label_eat_in'], $p['tax_label_take_away'], $p['color'], $p['sort_order'],
                (int) ($p['is_token_card'] ?? false), (int) ($p['only_in_events'] ?? false), (int) ($p['is_membership'] ?? false), (int) ($p['on_qr_menu'] ?? true), (int) ($p['is_deposit'] ?? false),
                (int) ($p['on_kiosk'] ?? false), (int) ($p['contains_alcohol'] ?? false)],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $p */
    public function updateProduct(int $organizationId, int $id, array $p): void
    {
        $this->db->query(
            'UPDATE POS_products SET category_id = ?, production_area_id = ?, name = ?, button_label = ?, description = ?, tax_label_eat_in = ?, tax_label_take_away = ?, color = ?, sort_order = ?,
                    is_token_card = ?, only_in_events = ?, is_membership = ?, on_qr_menu = ?, is_deposit = ?, on_kiosk = ?, contains_alcohol = ?
              WHERE organization_id = ? AND id = ?',
            [$p['category_id'], $p['production_area_id'], $p['name'], $p['button_label'], $p['description'], $p['tax_label_eat_in'], $p['tax_label_take_away'], $p['color'], $p['sort_order'],
                (int) ($p['is_token_card'] ?? false), (int) ($p['only_in_events'] ?? false), (int) ($p['is_membership'] ?? false), (int) ($p['on_qr_menu'] ?? true), (int) ($p['is_deposit'] ?? false),
                (int) ($p['on_kiosk'] ?? false), (int) ($p['contains_alcohol'] ?? false), $organizationId, $id],
        );
    }

    /** Sprint 23: wordt dit product als waarborg gebruikt (koppeling of bewegingen)? */
    public function depositInUse(int $organizationId, int $productId): bool
    {
        return $this->db->query(
            "SELECT 1 FROM POS_product_variants v
              WHERE v.organization_id = ? AND v.product_id = ?
                AND (EXISTS (SELECT 1 FROM POS_product_variants o WHERE o.organization_id = v.organization_id AND o.deposit_variant_id = v.id AND o.status = 'active')
                     OR EXISTS (SELECT 1 FROM POS_deposit_return_lines r WHERE r.organization_id = v.organization_id AND r.variant_id = v.id)
                     OR EXISTS (SELECT 1 FROM POS_supplier_empties e WHERE e.organization_id = v.organization_id AND e.variant_id = v.id))
              LIMIT 1",
            [$organizationId, $productId],
        )->fetchColumn() !== false && (int) $this->db->query('SELECT is_deposit FROM POS_products WHERE organization_id = ? AND id = ?', [$organizationId, $productId])->fetchColumn() === 1;
    }

    public function setProductStatus(int $organizationId, int $id, string $status): void
    {
        $this->db->query('UPDATE POS_products SET status = ? WHERE organization_id = ? AND id = ?', [$status, $organizationId, $id]);
    }

    // ---------------------------------------------------------------- varianten

    /** @return array<int, array<string, mixed>> id => variant */
    public function variantsOfProduct(int $organizationId, int $productId): array
    {
        $rows = $this->db->query(
            'SELECT id, name, price_cents, take_away_price_cents, plu, sort_order, status, token_count, member_price_cents, deposit_variant_id, deposit_qty FROM POS_product_variants WHERE organization_id = ? AND product_id = ?',
            [$organizationId, $productId],
        )->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = $row;
        }

        return $out;
    }

    /** @return array<string, mixed>|null variant met product-id */
    public function findVariant(int $organizationId, int $id): ?array
    {
        $row = $this->db->query(
            'SELECT v.id, v.product_id, v.name, v.price_cents, v.status, p.name AS product_name, p.is_deposit, p.status AS product_status
               FROM POS_product_variants v JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
              WHERE v.organization_id = ? AND v.id = ?',
            [$organizationId, $id],
        )->fetch();

        return $row === false ? null : $row;
    }

    public function pluTaken(int $organizationId, string $plu, ?int $exceptVariantId = null): bool
    {
        return $this->db->query('SELECT 1 FROM POS_product_variants WHERE organization_id = ? AND plu = ? AND id <> ?', [$organizationId, $plu, $exceptVariantId ?? 0])->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $v */
    public function createVariant(int $organizationId, int $productId, array $v, int $sortOrder): int
    {
        $this->db->query(
            'INSERT INTO POS_product_variants (organization_id, product_id, name, price_cents, take_away_price_cents, plu, sort_order, token_count, member_price_cents, deposit_variant_id, deposit_qty) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$organizationId, $productId, $v['name'], $v['price_cents'], $v['take_away_price_cents'], $v['plu'], $sortOrder, $v['token_count'] ?? null, $v['member_price_cents'] ?? null, $v['deposit_variant_id'] ?? null, $v['deposit_qty'] ?? null],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $v */
    public function updateVariant(int $organizationId, int $id, array $v, int $sortOrder): void
    {
        $this->db->query(
            "UPDATE POS_product_variants SET name = ?, price_cents = ?, take_away_price_cents = ?, plu = ?, sort_order = ?, status = 'active', token_count = ?, member_price_cents = ?, deposit_variant_id = ?, deposit_qty = ?
              WHERE organization_id = ? AND id = ?",
            [$v['name'], $v['price_cents'], $v['take_away_price_cents'], $v['plu'], $sortOrder, $v['token_count'] ?? null, $v['member_price_cents'] ?? null, $v['deposit_variant_id'] ?? null, $v['deposit_qty'] ?? null, $organizationId, $id],
        );
    }

    public function archiveVariant(int $organizationId, int $id): void
    {
        // PLU vrijgeven zodat de code opnieuw gebruikt kan worden.
        $this->db->query("UPDATE POS_product_variants SET status = 'archived', plu = NULL WHERE organization_id = ? AND id = ?", [$organizationId, $id]);
    }

    /** @return array{price_cents: ?int, is_available: bool}|null */
    public function locationSetting(int $variantId, int $locationId): ?array
    {
        $row = $this->db->query('SELECT price_cents, is_available FROM POS_variant_location_settings WHERE variant_id = ? AND location_id = ?', [$variantId, $locationId])->fetch();

        return $row === false ? null : ['price_cents' => $row['price_cents'] !== null ? (int) $row['price_cents'] : null, 'is_available' => (bool) $row['is_available']];
    }

    public function saveLocationSetting(int $organizationId, int $variantId, int $locationId, ?int $priceCents, bool $available, ?int $userId): void
    {
        $this->db->query(
            'INSERT INTO POS_variant_location_settings (organization_id, variant_id, location_id, price_cents, is_available, updated_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE price_cents = VALUES(price_cents), is_available = VALUES(is_available), updated_by_user_id = VALUES(updated_by_user_id)',
            [$organizationId, $variantId, $locationId, $priceCents, $available, $userId],
        );
    }

    // ---------------------------------------------------------------- extra's

    /** @return array<string, mixed>|null */
    public function findModifierGroup(int $organizationId, int $id): ?array
    {
        $row = $this->db->query('SELECT id, name, prompt, min_select, max_select, sort_order, is_active FROM POS_modifier_groups WHERE organization_id = ? AND id = ?', [$organizationId, $id])->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $g */
    public function createModifierGroup(int $organizationId, array $g): int
    {
        $this->db->query(
            'INSERT INTO POS_modifier_groups (organization_id, name, prompt, min_select, max_select, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$organizationId, $g['name'], $g['prompt'], $g['min_select'], $g['max_select'], $g['sort_order'], $g['is_active']],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @param array<string, mixed> $g */
    public function updateModifierGroup(int $organizationId, int $id, array $g): void
    {
        $this->db->query(
            'UPDATE POS_modifier_groups SET name = ?, prompt = ?, min_select = ?, max_select = ?, sort_order = ?, is_active = ? WHERE organization_id = ? AND id = ?',
            [$g['name'], $g['prompt'], $g['min_select'], $g['max_select'], $g['sort_order'], $g['is_active'], $organizationId, $id],
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function modifiersOfGroup(int $organizationId, int $groupId): array
    {
        $rows = $this->db->query('SELECT id, name, price_delta_cents, status FROM POS_modifiers WHERE organization_id = ? AND group_id = ?', [$organizationId, $groupId])->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['id']] = $row;
        }

        return $out;
    }

    public function createModifier(int $organizationId, int $groupId, string $name, int $priceDelta, int $sortOrder): int
    {
        $this->db->query('INSERT INTO POS_modifiers (organization_id, group_id, name, price_delta_cents, sort_order) VALUES (?, ?, ?, ?, ?)', [$organizationId, $groupId, $name, $priceDelta, $sortOrder]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updateModifier(int $organizationId, int $id, string $name, int $priceDelta, int $sortOrder): void
    {
        $this->db->query("UPDATE POS_modifiers SET name = ?, price_delta_cents = ?, sort_order = ?, status = 'active' WHERE organization_id = ? AND id = ?", [$name, $priceDelta, $sortOrder, $organizationId, $id]);
    }

    public function archiveModifier(int $organizationId, int $id): void
    {
        $this->db->query("UPDATE POS_modifiers SET status = 'archived' WHERE organization_id = ? AND id = ?", [$organizationId, $id]);
    }

    /** @param list<int> $groupIds */
    public function setProductModifierGroups(int $organizationId, int $productId, array $groupIds): void
    {
        $this->db->query('DELETE FROM POS_product_modifier_groups WHERE organization_id = ? AND product_id = ?', [$organizationId, $productId]);
        foreach (array_values($groupIds) as $i => $groupId) {
            $this->db->query('INSERT INTO POS_product_modifier_groups (organization_id, product_id, group_id, sort_order) VALUES (?, ?, ?, ?)', [$organizationId, $productId, $groupId, $i]);
        }
    }

    // ---------------------------------------------------------------- allergenen

    /** @param list<array{allergen: string, level: string}> $allergens */
    public function setProductAllergens(int $organizationId, int $productId, array $allergens): void
    {
        $this->db->query('DELETE FROM POS_product_allergens WHERE organization_id = ? AND product_id = ?', [$organizationId, $productId]);
        foreach ($allergens as $a) {
            $this->db->query('INSERT INTO POS_product_allergens (organization_id, product_id, allergen, level) VALUES (?, ?, ?, ?)', [$organizationId, $productId, $a['allergen'], $a['level']]);
        }
    }

    /** @param list<array{allergen: string, level: string}> $allergens */
    public function setModifierAllergens(int $organizationId, int $modifierId, array $allergens): void
    {
        $this->db->query('DELETE FROM POS_modifier_allergens WHERE organization_id = ? AND modifier_id = ?', [$organizationId, $modifierId]);
        foreach ($allergens as $a) {
            $this->db->query('INSERT INTO POS_modifier_allergens (organization_id, modifier_id, allergen, level) VALUES (?, ?, ?, ?)', [$organizationId, $modifierId, $a['allergen'], $a['level']]);
        }
    }

    // ---------------------------------------------------------------- volledige lijsten

    /**
     * Volledige catalogus van een organisatie (ook gearchiveerd/inactief), voor beheer.
     *
     * @return array<string, mixed>
     */
    public function full(int $organizationId): array
    {
        $products = $this->ints($this->db->query(
            'SELECT id, category_id, production_area_id, name, button_label, description, tax_label_eat_in, tax_label_take_away, color, sort_order, status, is_token_card, only_in_events, is_membership, on_qr_menu, is_deposit, on_kiosk, contains_alcohol
               FROM POS_products WHERE organization_id = ? ORDER BY sort_order, name, id',
            [$organizationId],
        )->fetchAll(), ['id', 'category_id', 'production_area_id', 'sort_order'], ['is_token_card', 'only_in_events', 'is_membership', 'on_qr_menu', 'is_deposit', 'on_kiosk', 'contains_alcohol']);
        $variants = $this->ints($this->db->query(
            'SELECT id, product_id, name, price_cents, take_away_price_cents, plu, sort_order, status, token_count, member_price_cents, deposit_variant_id, deposit_qty
               FROM POS_product_variants WHERE organization_id = ? ORDER BY sort_order, id',
            [$organizationId],
        )->fetchAll(), ['id', 'product_id', 'price_cents', 'take_away_price_cents', 'sort_order', 'token_count', 'member_price_cents', 'deposit_variant_id', 'deposit_qty']);
        $settings = $this->ints($this->db->query(
            'SELECT variant_id, location_id, price_cents, is_available FROM POS_variant_location_settings WHERE organization_id = ?',
            [$organizationId],
        )->fetchAll(), ['variant_id', 'location_id', 'price_cents'], ['is_available']);
        $links = $this->ints($this->db->query(
            'SELECT product_id, group_id FROM POS_product_modifier_groups WHERE organization_id = ? ORDER BY sort_order',
            [$organizationId],
        )->fetchAll(), ['product_id', 'group_id']);
        $productAllergens = $this->db->query('SELECT product_id, allergen, level FROM POS_product_allergens WHERE organization_id = ?', [$organizationId])->fetchAll();
        $groups = $this->ints($this->db->query(
            'SELECT id, name, prompt, min_select, max_select, sort_order, is_active, archived_at FROM POS_modifier_groups WHERE organization_id = ? ORDER BY sort_order, name',
            [$organizationId],
        )->fetchAll(), ['id', 'min_select', 'max_select', 'sort_order'], ['is_active']);
        $modifiers = $this->ints($this->db->query(
            'SELECT id, group_id, name, price_delta_cents, sort_order, status FROM POS_modifiers WHERE organization_id = ? ORDER BY sort_order, id',
            [$organizationId],
        )->fetchAll(), ['id', 'group_id', 'price_delta_cents', 'sort_order']);
        $modifierAllergens = $this->db->query('SELECT modifier_id, allergen, level FROM POS_modifier_allergens WHERE organization_id = ?', [$organizationId])->fetchAll();

        $settingsByVariant = [];
        foreach ($settings as $s) {
            $settingsByVariant[$s['variant_id']][] = ['location_id' => $s['location_id'], 'price_cents' => $s['price_cents'], 'is_available' => $s['is_available']];
        }
        $variantsByProduct = [];
        foreach ($variants as $v) {
            $v['location_settings'] = $settingsByVariant[$v['id']] ?? [];
            $variantsByProduct[$v['product_id']][] = $v;
        }
        $groupsByProduct = [];
        foreach ($links as $l) {
            $groupsByProduct[$l['product_id']][] = $l['group_id'];
        }
        $allergensByProduct = [];
        foreach ($productAllergens as $a) {
            $allergensByProduct[(int) $a['product_id']][] = ['allergen' => $a['allergen'], 'level' => $a['level']];
        }
        foreach ($products as &$p) {
            $p['variants'] = $variantsByProduct[$p['id']] ?? [];
            $p['modifier_group_ids'] = $groupsByProduct[$p['id']] ?? [];
            $p['allergens'] = $allergensByProduct[$p['id']] ?? [];
        }
        unset($p);

        $allergensByModifier = [];
        foreach ($modifierAllergens as $a) {
            $allergensByModifier[(int) $a['modifier_id']][] = ['allergen' => $a['allergen'], 'level' => $a['level']];
        }
        $modifiersByGroup = [];
        foreach ($modifiers as $m) {
            $m['allergens'] = $allergensByModifier[$m['id']] ?? [];
            $modifiersByGroup[$m['group_id']][] = $m;
        }
        foreach ($groups as &$g) {
            $g['modifiers'] = $modifiersByGroup[$g['id']] ?? [];
        }
        unset($g);

        return [
            'areas' => $this->areas($organizationId),
            'categories' => $this->categories($organizationId),
            'products' => $products,
            'modifier_groups' => $groups,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $intKeys
     * @param list<string> $boolKeys
     * @return list<array<string, mixed>>
     */
    private function ints(array $rows, array $intKeys, array $boolKeys = []): array
    {
        foreach ($rows as &$row) {
            foreach ($intKeys as $k) {
                if (array_key_exists($k, $row) && $row[$k] !== null) {
                    $row[$k] = (int) $row[$k];
                }
            }
            foreach ($boolKeys as $k) {
                $row[$k] = (bool) $row[$k];
            }
        }

        return $rows;
    }

    /**
     * Sprint 13 (R3): echt wissen met alles wat er rechtstreeks bij hoort. Staat het onderdeel al op
     * een bestelling, keukenbon, voorraadbeweging of (voor een categorie) bevat het nog producten,
     * dan weigert de database (23000) en wordt alles teruggedraaid.
     */
    public function hardDelete(int $org, string $kind, int $id): void
    {
        $this->db->transaction(function () use ($org, $kind, $id): void {
            $q = fn (string $sql) => $this->db->query($sql, [$org, $id]);
            switch ($kind) {
                case 'product':
                    $q('DELETE FROM POS_variant_location_settings WHERE organization_id = ? AND variant_id IN (SELECT id FROM POS_product_variants WHERE product_id = ?)');
                    $q('DELETE FROM POS_event_prices WHERE organization_id = ? AND variant_id IN (SELECT id FROM POS_product_variants WHERE product_id = ?)');
                    $q('DELETE FROM POS_product_allergens WHERE organization_id = ? AND product_id = ?');
                    $q('DELETE FROM POS_product_modifier_groups WHERE organization_id = ? AND product_id = ?');
                    $q('DELETE FROM POS_stock_items WHERE organization_id = ? AND product_id = ?');
                    $q('DELETE FROM POS_product_variants WHERE organization_id = ? AND product_id = ?');
                    $q('DELETE FROM POS_products WHERE organization_id = ? AND id = ?');
                    break;
                case 'category':
                    $q('DELETE FROM POS_categories WHERE organization_id = ? AND id = ?');
                    break;
                case 'modifier-group':
                    $q('DELETE FROM POS_modifier_allergens WHERE organization_id = ? AND modifier_id IN (SELECT id FROM POS_modifiers WHERE group_id = ?)');
                    $q('DELETE FROM POS_modifiers WHERE organization_id = ? AND group_id = ?');
                    $q('DELETE FROM POS_product_modifier_groups WHERE organization_id = ? AND group_id = ?');
                    $q('DELETE FROM POS_modifier_groups WHERE organization_id = ? AND id = ?');
                    break;
                case 'area':
                    $q('DELETE FROM POS_device_production_areas WHERE organization_id = ? AND production_area_id = ?');
                    $q('DELETE FROM POS_print_routes WHERE organization_id = ? AND production_area_id = ?');
                    $q('DELETE FROM POS_production_areas WHERE organization_id = ? AND id = ?');
                    break;
            }
        });
    }

    /** Verbergen (of terughalen). Producten gebruiken hun bestaande status "gearchiveerd". */
    public function setArchived(int $org, string $kind, int $id, ?string $at): void
    {
        if ($kind === 'product') {
            $this->setProductStatus($org, $id, $at !== null ? 'archived' : 'active');

            return;
        }
        $table = ['category' => 'POS_categories', 'modifier-group' => 'POS_modifier_groups', 'area' => 'POS_production_areas'][$kind];
        $this->db->query("UPDATE $table SET archived_at = ?, is_active = ? WHERE organization_id = ? AND id = ?", [$at, (int) ($at === null), $org, $id]);
    }
}
