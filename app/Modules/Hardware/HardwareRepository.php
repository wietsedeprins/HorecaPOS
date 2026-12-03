<?php

declare(strict_types=1);

namespace App\Modules\Hardware;

use App\Core\Database\Database;

/** Sprint 16: databank voor de hardwarecatalogus, pakketten, voorraad en aanvragen. */
final class HardwareRepository
{
    private const PRODUCT_COLS = 'id, category, name, text_nl, text_fr, text_en, label, tested_on, direct_print, link_url, link_shop, image IS NOT NULL AS has_image, sort_order, is_active';

    public function __construct(private Database $db)
    {
    }

    // ---------------------------------------------------------------- producten

    /** @return list<array<string, mixed>> */
    public function products(bool $activeOnly): array
    {
        return array_map([self::class, 'castProduct'], $this->db->query('SELECT ' . self::PRODUCT_COLS . ' FROM POS_hw_products'
            . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY sort_order, name')->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function product(int $id): ?array
    {
        $r = $this->db->query('SELECT ' . self::PRODUCT_COLS . ' FROM POS_hw_products WHERE id = ?', [$id])->fetch();

        return $r === false ? null : self::castProduct($r);
    }

    /** @param array<string, mixed> $p */
    public function saveProduct(?int $id, array $p): int
    {
        $cols = ['category', 'name', 'text_nl', 'text_fr', 'text_en', 'label', 'tested_on', 'direct_print', 'link_url', 'link_shop', 'sort_order', 'is_active'];
        $values = array_map(static fn (string $c): mixed => is_bool($p[$c]) ? (int) $p[$c] : $p[$c], $cols);
        if ($id === null) {
            $this->db->query('INSERT INTO POS_hw_products (' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols) - 1) . ')', $values);

            return (int) $this->db->pdo()->lastInsertId();
        }
        $this->db->query('UPDATE POS_hw_products SET ' . implode(' = ?, ', $cols) . ' = ? WHERE id = ?', array_merge($values, [$id]));

        return $id;
    }

    public function setImage(int $id, ?string $bytes, ?string $type): void
    {
        $this->db->query('UPDATE POS_hw_products SET image = ?, image_type = ? WHERE id = ?', [$bytes, $type, $id]);
    }

    /** @return array{0: string, 1: string}|null bytes en type */
    public function image(int $id): ?array
    {
        $r = $this->db->query('SELECT image, image_type FROM POS_hw_products WHERE id = ? AND is_active = 1 AND image IS NOT NULL', [$id])->fetch();

        return $r === false ? null : [(string) $r['image'], (string) $r['image_type']];
    }

    // ---------------------------------------------------------------- pakketten

    /** @return list<array<string, mixed>> */
    public function bundles(?string $kind, bool $activeOnly): array
    {
        $where = [];
        $params = [];
        if ($kind !== null) {
            $where[] = 'kind = ?';
            $params[] = $kind;
        }
        if ($activeOnly) {
            $where[] = 'is_active = 1';
        }
        $rows = $this->db->query('SELECT * FROM POS_hw_bundles' . ($where !== [] ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY sort_order, name', $params)->fetchAll();

        return array_map(fn (array $b): array => self::castBundle($b) + ['items' => $this->bundleItems((int) $b['id'])], $rows);
    }

    /** @return array<string, mixed>|null */
    public function bundle(int $id): ?array
    {
        $r = $this->db->query('SELECT * FROM POS_hw_bundles WHERE id = ?', [$id])->fetch();

        return $r === false ? null : self::castBundle($r) + ['items' => $this->bundleItems($id)];
    }

    /** @return list<array{product_id: int, quantity: int, name: string, category: string}> */
    public function bundleItems(int $bundleId): array
    {
        return array_map(static fn (array $r): array => ['product_id' => (int) $r['product_id'], 'quantity' => (int) $r['quantity'], 'name' => (string) $r['name'], 'category' => (string) $r['category']],
            $this->db->query('SELECT i.product_id, i.quantity, p.name, p.category FROM POS_hw_bundle_items i JOIN POS_hw_products p ON p.id = i.product_id WHERE i.bundle_id = ? ORDER BY p.sort_order, p.name', [$bundleId])->fetchAll());
    }

    /** @param array<string, mixed> $b @param list<array{product_id: int, quantity: int}> $items */
    public function saveBundle(?int $id, array $b, array $items): int
    {
        $cols = ['kind', 'name', 'text_nl', 'text_fr', 'text_en', 'price_cents', 'deposit_cents', 'shipping_cents', 'can_ship', 'can_pickup', 'is_active', 'sort_order'];
        $values = array_map(static fn (string $c): mixed => is_bool($b[$c]) ? (int) $b[$c] : $b[$c], $cols);

        return $this->db->transaction(function () use ($id, $cols, $values, $items): int {
            if ($id === null) {
                $this->db->query('INSERT INTO POS_hw_bundles (' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols) - 1) . ')', $values);
                $id = (int) $this->db->pdo()->lastInsertId();
            } else {
                $this->db->query('UPDATE POS_hw_bundles SET ' . implode(' = ?, ', $cols) . ' = ? WHERE id = ?', array_merge($values, [$id]));
                $this->db->query('DELETE FROM POS_hw_bundle_items WHERE bundle_id = ?', [$id]);
            }
            foreach ($items as $i) {
                $this->db->query('INSERT INTO POS_hw_bundle_items (bundle_id, product_id, quantity) VALUES (?, ?, ?)', [$id, $i['product_id'], $i['quantity']]);
            }

            return $id;
        });
    }

    // ---------------------------------------------------------------- voorraad

    /** @return list<array<string, mixed>> */
    public function units(): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'product_id' => (int) $r['product_id'], 'product' => $r['product'],
            'serial' => $r['serial'], 'state' => $r['state'], 'note' => $r['note']],
            $this->db->query('SELECT u.*, p.name AS product FROM POS_hw_units u JOIN POS_hw_products p ON p.id = u.product_id ORDER BY p.name, u.serial')->fetchAll());
    }

    public function saveUnit(?int $id, int $productId, string $serial, string $state, ?string $note): int
    {
        if ($id === null) {
            $this->db->query('INSERT INTO POS_hw_units (product_id, serial, state, note) VALUES (?, ?, ?, ?)', [$productId, $serial, $state, $note]);

            return (int) $this->db->pdo()->lastInsertId();
        }
        $this->db->query('UPDATE POS_hw_units SET product_id = ?, serial = ?, state = ?, note = ? WHERE id = ?', [$productId, $serial, $state, $note, $id]);

        return $id;
    }

    // ---------------------------------------------------------------- aanvragen

    /** @param array<string, mixed> $r */
    public function insertRequest(array $r): int
    {
        $this->db->query(
            'INSERT INTO POS_hw_requests (kind, bundle_id, name, email, organization, phone, wanted_date, message, lang, ip_prefix, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$r['kind'], $r['bundle_id'], $r['name'], $r['email'], $r['organization'], $r['phone'], $r['wanted_date'], $r['message'], $r['lang'], $r['ip_prefix'], $r['created_at']],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    /** @return list<array<string, mixed>> */
    public function requests(): array
    {
        return $this->db->query('SELECT r.*, b.name AS bundle FROM POS_hw_requests r LEFT JOIN POS_hw_bundles b ON b.id = r.bundle_id ORDER BY r.handled_at IS NULL DESC, r.id DESC LIMIT 200')->fetchAll();
    }

    public function handleRequest(int $id, string $now): bool
    {
        return $this->db->query('UPDATE POS_hw_requests SET handled_at = ? WHERE id = ? AND handled_at IS NULL', [$now, $id])->rowCount() === 1;
    }

    /** Aanvragen na 1 jaar wissen (privacy). */
    public function pruneRequests(string $before): int
    {
        return $this->db->query('DELETE FROM POS_hw_requests WHERE created_at < ?', [$before])->rowCount();
    }

    // ---------------------------------------------------------------- hulp

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castProduct(array $r): array
    {
        foreach (['id', 'sort_order'] as $k) {
            $r[$k] = (int) $r[$k];
        }
        foreach (['direct_print', 'has_image', 'is_active'] as $k) {
            $r[$k] = (bool) $r[$k];
        }

        return $r;
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private static function castBundle(array $r): array
    {
        foreach (['id', 'price_cents', 'deposit_cents', 'shipping_cents', 'sort_order'] as $k) {
            $r[$k] = (int) $r[$k];
        }
        foreach (['can_ship', 'can_pickup', 'is_active'] as $k) {
            $r[$k] = (bool) $r[$k];
        }
        unset($r['created_at']);

        return $r;
    }
}
