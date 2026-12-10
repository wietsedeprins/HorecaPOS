<?php

declare(strict_types=1);

namespace App\Modules\Stock;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\ValidationException;

/**
 * Voorraad voor alle producten (D, I10–I13). Hoeveelheden in duizendsten. Elke wijziging is een
 * beweging (append-only); de stand in POS_stock_items wordt in dezelfde transactie bijgewerkt.
 * Aftrekken bij versturen, terugzetten bij annuleren (I11); verbruik per variant met een factor
 * (I12); optioneel automatisch uitverkocht bij 0 (I13).
 */
final class StockService
{
    public const MAX_MILLI = 1_000_000_000; // 1 miljoen stuks per beweging

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    // ---------------------------------------------------------------- vanuit bestellen (in de transactie van de bestelling)

    /**
     * Verstuurde regels: voorraad eraf.
     *
     * @param list<array{line_id: int, variant_id: int, quantity: int}> $lines
     */
    /** Sprint 13: functie voorraad aan? Uit → geen bewegingen, geen automatisch uitverkocht. */
    public function enabled(int $org): bool
    {
        return (bool) $this->db->query('SELECT feature_stock FROM POS_organizations WHERE id = ?', [$org])->fetchColumn();
    }

    public function consume(int $org, int $loc, array $lines, ?int $userId, ?int $deviceId): void
    {
        if (!$this->enabled($org)) {
            return;
        }
        if ($lines === []) {
            return;
        }
        $variants = $this->variants($org, array_column($lines, 'variant_id'));
        // Altijd in dezelfde volgorde vergrendelen (op product), zodat twee kassa's elkaar niet blokkeren.
        usort($lines, static fn (array $a, array $b): int => ($variants[$a['variant_id']]['product_id'] ?? 0) <=> ($variants[$b['variant_id']]['product_id'] ?? 0));
        foreach ($lines as $l) {
            $v = $variants[$l['variant_id']] ?? null;
            if ($v === null) {
                continue;
            }
            $this->move($org, $loc, $v['product_id'], 'sale', -$l['quantity'] * $v['factor'], $l['line_id'], null, $userId, $deviceId);
        }
    }

    /**
     * Geannuleerde regels: precies terugzetten wat bij het versturen afging.
     *
     * @param list<int> $lineIds
     */
    public function restore(int $org, int $loc, array $lineIds, ?int $userId, ?int $deviceId): void
    {
        if (!$this->enabled($org)) {
            return;
        }
        if ($lineIds === []) {
            return;
        }
        $rows = $this->db->query(
            "SELECT order_line_id, product_id, SUM(quantity_milli) q FROM POS_stock_movements
              WHERE organization_id = ? AND order_line_id IN (" . implode(',', array_fill(0, count($lineIds), '?')) . ") AND type IN ('sale', 'void')
              GROUP BY order_line_id, product_id",
            array_merge([$org], $lineIds),
        )->fetchAll();
        foreach ($rows as $r) {
            if ((int) $r['q'] < 0) {
                $this->move($org, $loc, (int) $r['product_id'], 'void', -(int) $r['q'], (int) $r['order_line_id'], null, $userId, $deviceId);
            }
        }
    }

    // ---------------------------------------------------------------- beheer

    /** Levering (+) of correctie (+/−). */
    public function delivery(int $org, int $loc, int $productId, int $milli, ?string $reason, int $userId, string $type = 'delivery'): array
    {
        if ($milli === 0 || abs($milli) > self::MAX_MILLI || ($type === 'delivery' && $milli < 0)) {
            throw ValidationException::field('quantity', $type === 'delivery' ? 'Geef een aantal groter dan 0.' : 'Geef een aantal (positief of negatief), niet 0.');
        }
        $this->product($org, $productId);

        return $this->db->transaction(fn (): array => $this->move($org, $loc, $productId, $type, $milli, null, $reason, $userId, null));
    }

    /** Telling: de stand wordt het getelde aantal; het verschil wordt een beweging. */
    public function count(int $org, int $loc, int $productId, int $countedMilli, ?string $reason, int $userId): array
    {
        if ($countedMilli < 0 || $countedMilli > self::MAX_MILLI) {
            throw ValidationException::field('counted', 'Geef het getelde aantal (0 of meer).');
        }
        $this->product($org, $productId);

        return $this->db->transaction(function () use ($org, $loc, $productId, $countedMilli, $reason, $userId): array {
            $item = $this->lockItem($org, $loc, $productId);
            $diff = $countedMilli - $item['on_hand_milli'];
            $result = $this->move($org, $loc, $productId, 'count', $diff, null, $reason ?? 'Telling', $userId, null, true);
            $this->db->query('UPDATE POS_stock_items SET last_counted_at = ? WHERE organization_id = ? AND location_id = ? AND product_id = ?', [$this->now(), $org, $loc, $productId]);

            return $result;
        });
    }

    /** @param array{unit?: string, min_milli?: ?int, auto_soldout?: bool} $s */
    public function settings(int $org, int $loc, int $productId, array $s): void
    {
        $this->product($org, $productId);
        $this->db->transaction(function () use ($org, $loc, $productId, $s): void {
            $item = $this->lockItem($org, $loc, $productId);
            $this->db->query(
                'UPDATE POS_stock_items SET unit = ?, min_milli = ?, auto_soldout = ? WHERE id = ?',
                [$s['unit'] ?? $item['unit'], array_key_exists('min_milli', $s) ? $s['min_milli'] : $item['min_milli'], (int) ($s['auto_soldout'] ?? $item['auto_soldout']), $item['id']],
            );
            $this->applyAutoSoldout($org, $loc, $productId);
        });
    }

    public function setFactor(int $org, int $variantId, int $factorMilli): void
    {
        if ($factorMilli < 1 || $factorMilli > 1_000_000) {
            throw ValidationException::field('factor', 'Het verbruik per stuk moet tussen 0,001 en 1000 liggen.');
        }
        $n = $this->db->query('UPDATE POS_product_variants SET stock_factor_milli = ? WHERE organization_id = ? AND id = ?', [$factorMilli, $org, $variantId])->rowCount();
        if ($n === 0 && $this->db->query('SELECT 1 FROM POS_product_variants WHERE organization_id = ? AND id = ?', [$org, $variantId])->fetchColumn() === false) {
            throw HttpException::notFound();
        }
    }

    /** @return array<string, mixed> stand van alle (actieve) producten */
    public function overview(int $org, int $loc): array
    {
        $rows = $this->db->query(
            "SELECT p.id, p.name, c.name AS category, COALESCE(s.unit, 'stuk') AS unit, COALESCE(s.on_hand_milli, 0) AS on_hand, s.min_milli, COALESCE(s.auto_soldout, 0) AS auto_soldout,
                    s.last_counted_at,
                    (SELECT m.created_at FROM POS_stock_movements m WHERE m.location_id = ? AND m.product_id = p.id ORDER BY m.id DESC LIMIT 1) AS last_movement
               FROM POS_products p
               JOIN POS_categories c ON c.organization_id = p.organization_id AND c.id = p.category_id
               LEFT JOIN POS_stock_items s ON s.organization_id = p.organization_id AND s.location_id = ? AND s.product_id = p.id
              WHERE p.organization_id = ? AND p.status = 'active' ORDER BY c.sort_order, c.name, p.sort_order, p.name",
            [$loc, $loc, $org],
        )->fetchAll();
        $variants = [];
        foreach ($this->db->query("SELECT id, product_id, name, stock_factor_milli FROM POS_product_variants WHERE organization_id = ? AND status = 'active' ORDER BY sort_order, id", [$org])->fetchAll() as $v) {
            $variants[(int) $v['product_id']][] = ['id' => (int) $v['id'], 'name' => $v['name'], 'factor_milli' => (int) $v['stock_factor_milli']];
        }

        return ['products' => array_map(static fn (array $r): array => [
            'product_id' => (int) $r['id'], 'name' => $r['name'], 'category' => $r['category'], 'unit' => $r['unit'],
            'on_hand_milli' => (int) $r['on_hand'], 'min_milli' => $r['min_milli'] !== null ? (int) $r['min_milli'] : null, 'auto_soldout' => (bool) $r['auto_soldout'],
            'low' => $r['min_milli'] !== null && (int) $r['on_hand'] < (int) $r['min_milli'], 'last_counted_at' => $r['last_counted_at'], 'last_movement' => $r['last_movement'],
            'variants' => $variants[(int) $r['id']] ?? [],
        ], $rows)];
    }

    /** @return list<array<string, mixed>> bewegingen, nieuwste eerst */
    public function movements(int $org, int $loc, ?int $productId, int $limit = 200): array
    {
        $sql = 'SELECT m.*, p.name AS product, u.display_name AS who, d.name AS device FROM POS_stock_movements m
                  JOIN POS_products p ON p.organization_id = m.organization_id AND p.id = m.product_id
                  LEFT JOIN POS_users u ON u.organization_id = m.organization_id AND u.id = m.user_id
                  LEFT JOIN POS_devices d ON d.organization_id = m.organization_id AND d.id = m.device_id
                 WHERE m.organization_id = ? AND m.location_id = ?';
        $params = [$org, $loc];
        if ($productId !== null) {
            $sql .= ' AND m.product_id = ?';
            $params[] = $productId;
        }

        return array_map(static fn (array $r): array => [
            'at' => $r['created_at'], 'product_id' => (int) $r['product_id'], 'product' => $r['product'], 'type' => $r['type'],
            'quantity_milli' => (int) $r['quantity_milli'], 'on_hand_after_milli' => (int) $r['on_hand_after_milli'], 'reason' => $r['reason'],
            'who' => $r['who'], 'device' => $r['device'], 'order_line_id' => $r['order_line_id'] !== null ? (int) $r['order_line_id'] : null,
        ], $this->db->query($sql . ' ORDER BY m.id DESC LIMIT ' . max(1, min(1000, $limit)), $params)->fetchAll());
    }

    /** @return list<array<string, mixed>> producten onder hun minimum (melding op kassa en in beheer) */
    public function low(int $org, int $loc): array
    {
        return array_map(static fn (array $r): array => ['product_id' => (int) $r['product_id'], 'name' => $r['name'], 'unit' => $r['unit'],
            'on_hand_milli' => (int) $r['on_hand_milli'], 'min_milli' => (int) $r['min_milli']], $this->db->query(
            "SELECT s.product_id, p.name, s.unit, s.on_hand_milli, s.min_milli FROM POS_stock_items s
               JOIN POS_products p ON p.organization_id = s.organization_id AND p.id = s.product_id AND p.status = 'active'
              WHERE s.organization_id = ? AND s.location_id = ? AND s.min_milli IS NOT NULL AND s.on_hand_milli < s.min_milli ORDER BY p.name",
            [$org, $loc],
        )->fetchAll());
    }

    // ---------------------------------------------------------------- intern

    /**
     * Eén beweging + nieuwe stand (verwacht een lopende transactie).
     *
     * @return array{product_id: int, on_hand_milli: int}
     */
    private function move(int $org, int $loc, int $productId, string $type, int $milli, ?int $lineId, ?string $reason, ?int $userId, ?int $deviceId, bool $locked = false): array
    {
        if (!$locked) {
            $this->lockItem($org, $loc, $productId);
        }
        $this->db->query('UPDATE POS_stock_items SET on_hand_milli = on_hand_milli + ? WHERE organization_id = ? AND location_id = ? AND product_id = ?', [$milli, $org, $loc, $productId]);
        $after = (int) $this->db->query('SELECT on_hand_milli FROM POS_stock_items WHERE organization_id = ? AND location_id = ? AND product_id = ?', [$org, $loc, $productId])->fetchColumn();
        $this->db->query(
            'INSERT INTO POS_stock_movements (organization_id, location_id, product_id, type, quantity_milli, on_hand_after_milli, order_line_id, reason, user_id, device_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$org, $loc, $productId, $type, $milli, $after, $lineId, $reason, $userId, $deviceId, $this->now()],
        );
        $this->applyAutoSoldout($org, $loc, $productId);

        return ['product_id' => $productId, 'on_hand_milli' => $after];
    }

    /** Vergrendelt (of maakt) de voorraadrij van een product. @return array<string, mixed> */
    private function lockItem(int $org, int $loc, int $productId): array
    {
        $this->db->query('INSERT IGNORE INTO POS_stock_items (organization_id, location_id, product_id) VALUES (?, ?, ?)', [$org, $loc, $productId]);
        $row = $this->db->query('SELECT * FROM POS_stock_items WHERE organization_id = ? AND location_id = ? AND product_id = ? FOR UPDATE', [$org, $loc, $productId])->fetch();

        return ['id' => (int) $row['id'], 'unit' => $row['unit'], 'on_hand_milli' => (int) $row['on_hand_milli'],
            'min_milli' => $row['min_milli'] !== null ? (int) $row['min_milli'] : null, 'auto_soldout' => (int) $row['auto_soldout']];
    }

    /**
     * I13: bij 0 of minder alle varianten van het product in deze vestiging uitverkocht; bij meer
     * dan 0 (na levering of telling) weer beschikbaar. Alleen als de stand de grens kruist.
     */
    private function applyAutoSoldout(int $org, int $loc, int $productId): void
    {
        $item = $this->db->query('SELECT on_hand_milli, auto_soldout FROM POS_stock_items WHERE organization_id = ? AND location_id = ? AND product_id = ?', [$org, $loc, $productId])->fetch();
        if ($item === false || !(int) $item['auto_soldout']) {
            return;
        }
        $available = (int) $item['on_hand_milli'] > 0;
        $changed = 0;
        foreach ($this->db->query("SELECT id FROM POS_product_variants WHERE organization_id = ? AND product_id = ? AND status = 'active'", [$org, $productId])->fetchAll(\PDO::FETCH_COLUMN) as $variantId) {
            $current = $this->db->query('SELECT is_available FROM POS_variant_location_settings WHERE variant_id = ? AND location_id = ?', [$variantId, $loc])->fetchColumn();
            $isAvailable = $current === false ? true : (bool) $current;
            if ($isAvailable !== $available) {
                $this->db->query(
                    'INSERT INTO POS_variant_location_settings (organization_id, variant_id, location_id, price_cents, is_available) VALUES (?, ?, ?, NULL, ?)
                     ON DUPLICATE KEY UPDATE is_available = VALUES(is_available)',
                    [$org, $variantId, $loc, $available ? 1 : 0],
                );
                $changed++;
            }
        }
        if ($changed > 0) {
            $this->db->query('UPDATE POS_organizations SET catalog_version = catalog_version + 1 WHERE id = ?', [$org]); // kassa's laden de catalogus opnieuw
        }
    }

    /** @param list<int> $ids @return array<int, array{product_id: int, factor: int}> */
    private function variants(int $org, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $out = [];
        foreach ($this->db->query(
            'SELECT id, product_id, stock_factor_milli FROM POS_product_variants WHERE organization_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
            array_merge([$org], $ids),
        )->fetchAll() as $r) {
            $out[(int) $r['id']] = ['product_id' => (int) $r['product_id'], 'factor' => (int) $r['stock_factor_milli']];
        }

        return $out;
    }

    private function product(int $org, int $productId): void
    {
        if ($this->db->query('SELECT 1 FROM POS_products WHERE organization_id = ? AND id = ?', [$org, $productId])->fetchColumn() === false) {
            throw HttpException::notFound();
        }
    }

    private function now(): string
    {
        return SystemClock::toDb($this->clock->now());
    }
}
