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

/**
 * Sprint 26: menu's met een eigen prijs (kassa en kiosk), suggesties per product.
 *
 * Een menu = keuzevakken (bv. "Burger", "Bijgerecht", "Drank") met per vak de producten die
 * mogen, eventueel met een meerprijs. Verkocht wordt het als gewone orderregels per onderdeel:
 * keuken en bar, voorraad, btw en rapporten blijven per product. De menuprijs wordt verdeeld over
 * de onderdelen (MenuMath), en het menu wordt als geheel geannuleerd.
 */
final class MenuService
{
    public const MAX_SLOTS = 6;
    public const MAX_OPTIONS = 40;
    public const MAX_SUGGESTIONS = 4;

    public function __construct(
        private Database $db,
        private CatalogRepository $catalog,
        private Authorizer $authz,
        private AuditLogger $audit,
    ) {
    }

    // ---------------------------------------------------------------- beheer

    /** @return list<array<string, mixed>> alle menu's (ook gearchiveerde), met vakken en keuzes */
    public function adminList(AuthContext $ctx): array
    {
        if (!$ctx->can(Permission::CATALOG_MANAGE) && !$ctx->can(Permission::CATALOG_AVAILABILITY)) {
            throw HttpException::forbidden('Je hebt geen toegang tot de catalogus.');
        }

        return $this->definitions($ctx->organizationId, false);
    }

    /**
     * @param array<string, mixed> $data name, description?, category_id, price_cents, take_away_price_cents?, on_kiosk?, sort_order?,
     *                                   slots[{name, options[{variant_id, extra_cents?}]}]
     */
    public function save(AuthContext $ctx, ?int $id, array $data): int
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $org = $ctx->organizationId;
        if ($id !== null && $this->menuRow($org, $id) === null) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $name = trim((string) $in->string('name', true, 60, 1));
        $description = $in->string('description', false, 255);
        $categoryId = $in->int('category_id', true, 1);
        $price = $in->int('price_cents', true, 0, 1_000_000);
        $takeAway = $in->int('take_away_price_cents', false, 0, 1_000_000);
        $sort = $in->int('sort_order', false, 0, 65535) ?? 0;
        $rawSlots = $in->list('slots', true, self::MAX_SLOTS) ?? [];
        $in->validate();
        $onKiosk = ($data['on_kiosk'] ?? false) === true;
        if ($this->catalog->findCategory($org, (int) $categoryId) === null) {
            throw ValidationException::field('category_id', 'Onbekende categorie.');
        }
        if (count($rawSlots) < 2) {
            throw ValidationException::field('slots', 'Een menu heeft minstens twee onderdelen (bv. burger en drank).');
        }
        $slots = [];
        $errors = [];
        foreach ($rawSlots as $i => $raw) {
            $si = new Input(is_array($raw) ? $raw : []);
            $slotName = trim((string) $si->string('name', true, 40, 1));
            $rawOptions = $si->list('options', true, self::MAX_OPTIONS) ?? [];
            try {
                $si->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $f => $m) {
                    $errors["slots.$i.$f"] = $m;
                }
                continue;
            }
            if ($rawOptions === []) {
                $errors["slots.$i.options"] = 'Kies minstens één product.';
                continue;
            }
            $options = [];
            foreach ($rawOptions as $j => $o) {
                $oi = new Input(is_array($o) ? $o : []);
                $variantId = (int) $oi->int('variant_id', true, 1);
                $extra = (int) ($oi->int('extra_cents', false, 0, 100_000) ?? 0);
                try {
                    $oi->validate();
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $f => $m) {
                        $errors["slots.$i.options.$j.$f"] = $m;
                    }
                    continue;
                }
                $v = $this->variant($org, $variantId);
                if ($v === null) {
                    $errors["slots.$i.options.$j.variant_id"] = 'Onbekend product.';
                    continue;
                }
                if ((bool) $v['is_deposit'] || (bool) $v['is_token_card'] || (bool) $v['is_membership']) {
                    $errors["slots.$i.options.$j.variant_id"] = 'Waarborgen, drankkaarten en lidgeld kunnen niet in een menu.';
                    continue;
                }
                if ($onKiosk && ((bool) $v['contains_alcohol'])) {
                    $errors["slots.$i.options.$j.variant_id"] = 'Een menu met alcohol (' . $v['product_name'] . ') kan niet op de kiosk.';
                    continue;
                }
                if (isset($options[$variantId])) {
                    $errors["slots.$i.options.$j.variant_id"] = 'Dit product staat er al bij.';
                    continue;
                }
                $options[$variantId] = ['variant_id' => $variantId, 'extra_cents' => $extra];
            }
            $slots[] = ['name' => $slotName, 'options' => array_values($options)];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $id = $this->db->transaction(function () use ($org, $id, $name, $description, $categoryId, $price, $takeAway, $onKiosk, $sort, $slots): int {
            $fields = [$name, $description !== null && trim($description) !== '' ? trim($description) : null, $categoryId, $price, $takeAway, (int) $onKiosk, $sort];
            if ($id === null) {
                $this->db->query(
                    'INSERT INTO POS_menus (name, description, category_id, price_cents, take_away_price_cents, on_kiosk, sort_order, organization_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [...$fields, $org],
                );
                $id = (int) $this->db->pdo()->lastInsertId();
            } else {
                $this->db->query(
                    'UPDATE POS_menus SET name = ?, description = ?, category_id = ?, price_cents = ?, take_away_price_cents = ?, on_kiosk = ?, sort_order = ? WHERE organization_id = ? AND id = ?',
                    [...$fields, $org, $id],
                );
            }
            // Vakken op hun plaats bijwerken (zo blijven vertalingen van een vak staan).
            $existing = [];
            foreach ($this->db->query('SELECT id, position FROM POS_menu_slots WHERE organization_id = ? AND menu_id = ?', [$org, $id])->fetchAll() as $r) {
                $existing[(int) $r['position']] = (int) $r['id'];
            }
            foreach ($slots as $pos => $slot) {
                if (isset($existing[$pos])) {
                    $slotId = $existing[$pos];
                    $this->db->query('UPDATE POS_menu_slots SET name = ? WHERE organization_id = ? AND id = ?', [$slot['name'], $org, $slotId]);
                    $this->db->query('DELETE FROM POS_menu_slot_options WHERE organization_id = ? AND slot_id = ?', [$org, $slotId]);
                } else {
                    $this->db->query('INSERT INTO POS_menu_slots (organization_id, menu_id, name, position) VALUES (?, ?, ?, ?)', [$org, $id, $slot['name'], $pos]);
                    $slotId = (int) $this->db->pdo()->lastInsertId();
                }
                foreach ($slot['options'] as $k => $o) {
                    $this->db->query('INSERT INTO POS_menu_slot_options (organization_id, slot_id, variant_id, extra_cents, position) VALUES (?, ?, ?, ?, ?)',
                        [$org, $slotId, $o['variant_id'], $o['extra_cents'], $k]);
                }
            }
            $this->db->query('DELETE FROM POS_menu_slots WHERE organization_id = ? AND menu_id = ? AND position >= ?', [$org, $id, count($slots)]);
            $this->catalog->bumpVersion($org);

            return $id;
        });
        $this->audit->record($org, 'catalog.menu_saved', null, $ctx->userId, null, 'menu', $id, ['name' => $name, 'price_cents' => $price, 'on_kiosk' => $onKiosk]);

        return $id;
    }

    /** Archiveren (verdwijnt van kassa en kiosk) of terughalen. */
    public function setArchived(AuthContext $ctx, int $id, bool $archived): void
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        if ($this->menuRow($ctx->organizationId, $id) === null) {
            throw HttpException::notFound();
        }
        $this->db->query('UPDATE POS_menus SET status = ? WHERE organization_id = ? AND id = ?', [$archived ? 'archived' : 'active', $ctx->organizationId, $id]);
        $this->catalog->bumpVersion($ctx->organizationId);
        $this->audit->record($ctx->organizationId, $archived ? 'catalog.menu_archived' : 'catalog.menu_restored', null, $ctx->userId, null, 'menu', $id);
    }

    /** Verwijderen kan alleen als het menu nooit verkocht werd; anders archiveren. */
    public function delete(AuthContext $ctx, int $id): void
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $org = $ctx->organizationId;
        if ($this->menuRow($org, $id) === null) {
            throw HttpException::notFound();
        }
        if ($this->db->query('SELECT 1 FROM POS_order_lines WHERE organization_id = ? AND menu_id = ? LIMIT 1', [$org, $id])->fetchColumn() !== false) {
            throw HttpException::conflict('menu_sold', 'Dit menu werd al verkocht en blijft in de rapporten. Archiveer het in de plaats.');
        }
        $this->db->transaction(function () use ($org, $id): void {
            $this->db->query("DELETE FROM POS_translations WHERE organization_id = ? AND ((entity = 'menu' AND entity_id = ?)
                               OR (entity = 'menu_slot' AND entity_id IN (SELECT id FROM POS_menu_slots WHERE organization_id = ? AND menu_id = ?)))", [$org, $id, $org, $id]);
            $this->db->query('DELETE FROM POS_menus WHERE organization_id = ? AND id = ?', [$org, $id]);
            $this->catalog->bumpVersion($org);
        });
        $this->audit->record($org, 'catalog.menu_deleted', null, $ctx->userId, null, 'menu', $id);
    }

    // ---------------------------------------------------------------- suggesties

    /** @return array<int, list<int>> product_id => voorgestelde product_id's */
    public function suggestions(int $org): array
    {
        $out = [];
        foreach ($this->db->query('SELECT product_id, suggested_product_id FROM POS_product_suggestions WHERE organization_id = ? ORDER BY product_id, position', [$org])->fetchAll() as $r) {
            $out[(int) $r['product_id']][] = (int) $r['suggested_product_id'];
        }

        return $out;
    }

    /** @param array<string, mixed> $data product_ids */
    public function saveSuggestions(AuthContext $ctx, int $productId, array $data): void
    {
        $this->authz->require($ctx, Permission::CATALOG_MANAGE);
        $org = $ctx->organizationId;
        if ($this->catalog->findProduct($org, $productId) === null) {
            throw HttpException::notFound();
        }
        $in = new Input($data);
        $ids = $in->list('product_ids', false, self::MAX_SUGGESTIONS) ?? [];
        $in->validate();
        $clean = [];
        foreach ($ids as $sid) {
            if (!is_int($sid) || $sid === $productId || in_array($sid, $clean, true)) {
                throw ValidationException::field('product_ids', 'Ongeldige of dubbele suggestie.');
            }
            if ($this->catalog->findProduct($org, $sid) === null) {
                throw ValidationException::field('product_ids', 'Onbekend product.');
            }
            $clean[] = $sid;
        }
        $this->db->transaction(function () use ($org, $productId, $clean): void {
            $this->db->query('DELETE FROM POS_product_suggestions WHERE organization_id = ? AND product_id = ?', [$org, $productId]);
            foreach ($clean as $pos => $sid) {
                $this->db->query('INSERT INTO POS_product_suggestions (organization_id, product_id, suggested_product_id, position) VALUES (?, ?, ?, ?)', [$org, $productId, $sid, $pos]);
            }
            $this->catalog->bumpVersion($org);
        });
        $this->audit->record($org, 'catalog.suggestions_saved', null, $ctx->userId, null, 'product', $productId, ['product_ids' => $clean]);
    }

    // ---------------------------------------------------------------- toestellen en prijs

    /**
     * Menu's voor een toestel: alleen actieve menu's in een zichtbare categorie, en per vak alleen
     * producten die het toestel kan verkopen. Een vak zonder beschikbare keuze → menu uitverkocht.
     *
     * @param list<array<string, mixed>> $products producten zoals DeviceCatalog ze geeft
     * @param list<int> $categoryIds zichtbare categorieën
     * @return list<array<string, mixed>>
     */
    public function forDevice(int $org, array $products, array $categoryIds): array
    {
        $variants = [];
        foreach ($products as $p) {
            foreach ($p['variants'] as $v) {
                $variants[$v['id']] = ['product_id' => $p['id'], 'is_available' => $v['is_available']];
            }
        }
        $out = [];
        foreach ($this->definitions($org, true) as $m) {
            if (!in_array($m['category_id'], $categoryIds, true)) {
                continue;
            }
            $available = true;
            $slots = [];
            foreach ($m['slots'] as $s) {
                $options = [];
                foreach ($s['options'] as $o) {
                    if (!isset($variants[$o['variant_id']])) {
                        continue; // niet te koop op dit toestel (verborgen, gearchiveerd, alleen tijdens evenementen)
                    }
                    $options[] = $o + ['product_id' => $variants[$o['variant_id']]['product_id'], 'is_available' => $variants[$o['variant_id']]['is_available']];
                }
                if (array_filter($options, static fn (array $o): bool => $o['is_available']) === []) {
                    $available = false;
                }
                $slots[] = ['id' => $s['id'], 'name' => $s['name'], 'options' => $options];
            }
            $out[] = [
                'id' => $m['id'], 'category_id' => $m['category_id'], 'name' => $m['name'], 'description' => $m['description'],
                'price_cents' => $m['price_cents'], 'take_away_price_cents' => $m['take_away_price_cents'] ?? $m['price_cents'],
                'on_kiosk' => $m['on_kiosk'], 'is_available' => $available, 'slots' => $slots,
            ];
        }

        return $out;
    }

    /**
     * Definitie van één actief menu om te verkopen (prijs op de server).
     *
     * @return array<string, mixed>|null id, name, price_cents, take_away_price_cents, slots[id => [variant_id => extra_cents]]
     */
    public function forSale(int $org, int $menuId): ?array
    {
        foreach ($this->definitions($org, true, $menuId) as $m) {
            $slots = [];
            foreach ($m['slots'] as $s) {
                $slots[$s['id']] = array_column($s['options'], 'extra_cents', 'variant_id');
            }

            return ['id' => $m['id'], 'name' => $m['name'], 'price_cents' => $m['price_cents'], 'take_away_price_cents' => $m['take_away_price_cents'],
                'on_kiosk' => $m['on_kiosk'], 'slots' => $slots];
        }

        return null;
    }

    // ---------------------------------------------------------------- intern

    /** @return list<array<string, mixed>> */
    private function definitions(int $org, bool $activeOnly, ?int $menuId = null): array
    {
        $where = 'organization_id = ?' . ($activeOnly ? " AND status = 'active'" : '') . ($menuId !== null ? ' AND id = ?' : '');
        $menus = $this->db->query("SELECT * FROM POS_menus WHERE $where ORDER BY sort_order, name", $menuId !== null ? [$org, $menuId] : [$org])->fetchAll();
        if ($menus === []) {
            return [];
        }
        $ids = array_map(static fn (array $m): int => (int) $m['id'], $menus);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $slots = $this->db->query("SELECT id, menu_id, name, position FROM POS_menu_slots WHERE organization_id = ? AND menu_id IN ($in) ORDER BY menu_id, position", [$org, ...$ids])->fetchAll();
        $options = [];
        if ($slots !== []) {
            $slotIds = array_map(static fn (array $s): int => (int) $s['id'], $slots);
            $sin = implode(',', array_fill(0, count($slotIds), '?'));
            foreach ($this->db->query(
                "SELECT o.slot_id, o.variant_id, o.extra_cents, p.name AS product_name, v.name AS variant_name, p.contains_alcohol
                   FROM POS_menu_slot_options o
                   JOIN POS_product_variants v ON v.organization_id = o.organization_id AND v.id = o.variant_id
                   JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
                  WHERE o.organization_id = ? AND o.slot_id IN ($sin) ORDER BY o.slot_id, o.position",
                [$org, ...$slotIds],
            )->fetchAll() as $o) {
                $options[(int) $o['slot_id']][] = [
                    'variant_id' => (int) $o['variant_id'], 'extra_cents' => (int) $o['extra_cents'],
                    'name' => $o['product_name'] . ($o['variant_name'] !== null ? ' ' . $o['variant_name'] : ''), 'contains_alcohol' => (bool) $o['contains_alcohol'],
                ];
            }
        }
        $byMenu = [];
        foreach ($slots as $s) {
            $byMenu[(int) $s['menu_id']][] = ['id' => (int) $s['id'], 'name' => $s['name'], 'options' => $options[(int) $s['id']] ?? []];
        }

        return array_map(static fn (array $m): array => [
            'id' => (int) $m['id'], 'category_id' => (int) $m['category_id'], 'name' => $m['name'], 'description' => $m['description'],
            'price_cents' => (int) $m['price_cents'], 'take_away_price_cents' => $m['take_away_price_cents'] !== null ? (int) $m['take_away_price_cents'] : null,
            'on_kiosk' => (bool) $m['on_kiosk'], 'status' => $m['status'], 'sort_order' => (int) $m['sort_order'],
            'slots' => $byMenu[(int) $m['id']] ?? [],
        ], $menus);
    }

    /** @return array<string, mixed>|null */
    private function menuRow(int $org, int $id): ?array
    {
        $r = $this->db->query('SELECT * FROM POS_menus WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $r === false ? null : $r;
    }

    /** @return array<string, mixed>|null */
    private function variant(int $org, int $variantId): ?array
    {
        $r = $this->db->query(
            "SELECT v.id, p.name AS product_name, p.is_deposit, p.is_token_card, p.is_membership, p.contains_alcohol
               FROM POS_product_variants v JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
              WHERE v.organization_id = ? AND v.id = ? AND v.status = 'active' AND p.status = 'active'",
            [$org, $variantId],
        )->fetch();

        return $r === false ? null : $r;
    }
}
