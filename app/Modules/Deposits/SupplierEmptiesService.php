<?php

declare(strict_types=1);

namespace App\Modules\Deposits;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Audit\AuditLogger;
use PDOException;

/**
 * Sprint 23 (3b): leeggoed bij de drankenhandel. Vol ontvangen = waarborg betaald aan de
 * leverancier ("in"); leeg terug = waarborg terug ("out"). Saldo = tegoed bij de leverancier.
 * De betaling zelf gebeurt meestal via de bank en blijft buiten de kassa.
 */
final class SupplierEmptiesService
{
    private const MAX_CENTS = 1_000_000;

    public function __construct(
        private Database $db,
        private AuditLogger $audit,
        private ClockInterface $clock,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function suppliers(int $org): array
    {
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => $r['name'], 'note' => $r['note'], 'is_active' => (bool) $r['is_active']],
            $this->db->query('SELECT id, name, note, is_active FROM POS_suppliers WHERE organization_id = ? ORDER BY is_active DESC, name', [$org])->fetchAll());
    }

    /** Actieve waarborgartikelen (voor de keuzelijst bij een leeggoedbeweging). @return list<array<string, mixed>> */
    public function depositVariants(int $org): array
    {
        return array_map(static fn (array $r): array => ['variant_id' => (int) $r['id'], 'name' => $r['name'], 'price_cents' => (int) $r['price_cents']],
            $this->db->query(
                "SELECT v.id, TRIM(CONCAT(p.name, ' ', COALESCE(v.name, ''))) AS name, v.price_cents
                   FROM POS_product_variants v JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
                  WHERE v.organization_id = ? AND p.is_deposit = 1 AND p.status = 'active' AND v.status = 'active' ORDER BY p.sort_order, p.name, v.sort_order, v.id",
                [$org],
            )->fetchAll());
    }

    /** @param array<string, mixed> $data name, note?, is_active? */
    public function saveSupplier(int $org, int $userId, ?int $id, array $data): int
    {
        $in = new Input($data);
        $name = trim((string) $in->string('name', true, 100, 2));
        $note = $in->string('note', false, 200);
        $active = $data['is_active'] ?? true;
        if (!is_bool($active)) {
            $in->addError('is_active', 'Moet true of false zijn.');
        }
        $in->validate();
        if ($id !== null && $this->db->query('SELECT 1 FROM POS_suppliers WHERE organization_id = ? AND id = ?', [$org, $id])->fetchColumn() === false) {
            throw HttpException::notFound();
        }
        try {
            if ($id === null) {
                $this->db->query('INSERT INTO POS_suppliers (organization_id, name, note, is_active, created_at) VALUES (?, ?, ?, ?, ?)',
                    [$org, $name, $note, (int) $active, SystemClock::toDb($this->clock->now())]);
                $id = (int) $this->db->pdo()->lastInsertId();
            } else {
                $this->db->query('UPDATE POS_suppliers SET name = ?, note = ?, is_active = ? WHERE organization_id = ? AND id = ?', [$name, $note, (int) $active, $org, $id]);
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                throw ValidationException::field('name', 'Er is al een leverancier met deze naam.');
            }
            throw $e;
        }
        $this->audit->record($org, 'supplier.saved', null, $userId, null, 'supplier', $id, ['name' => $name, 'active' => $active]);

        return $id;
    }

    /**
     * @param array<string, mixed> $data supplier_id, variant_id, direction (in|out), quantity, unit_cents, moved_on?, reference?
     * @return array<string, mixed>
     */
    public function move(int $org, int $loc, int $userId, array $data): array
    {
        $in = new Input($data);
        $supplierId = $in->int('supplier_id', true, 1);
        $variantId = $in->int('variant_id', true, 1);
        $direction = $in->oneOf('direction', ['in', 'out'], true);
        $qty = $in->int('quantity', true, 1, 100_000);
        $unit = $in->int('unit_cents', true, 0, self::MAX_CENTS);
        $movedOn = $in->string('moved_on', false, 10);
        $reference = $in->string('reference', false, 60);
        $in->validate();
        if ($movedOn !== null && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $movedOn) !== 1 || \DateTimeImmutable::createFromFormat('!Y-m-d', $movedOn) === false)) {
            throw ValidationException::field('moved_on', 'Datum als JJJJ-MM-DD.');
        }
        $today = $this->clock->now()->format('Y-m-d');
        $movedOn ??= $today;
        if ($movedOn > $today) {
            throw ValidationException::field('moved_on', 'Geen datum in de toekomst.');
        }
        $supplier = $this->db->query('SELECT name, is_active FROM POS_suppliers WHERE organization_id = ? AND id = ?', [$org, $supplierId])->fetch();
        if ($supplier === false || (int) $supplier['is_active'] !== 1) {
            throw ValidationException::field('supplier_id', 'Kies een actieve leverancier.');
        }
        $item = $this->db->query('SELECT p.name FROM POS_product_variants v JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
                                   WHERE v.organization_id = ? AND v.id = ? AND p.is_deposit = 1', [$org, $variantId])->fetchColumn();
        if ($item === false) {
            throw ValidationException::field('variant_id', 'Kies een waarborgartikel (Beheer → Catalogus, vinkje "Waarborg").');
        }
        if ($direction === 'out') {
            $saldo = (int) $this->db->query("SELECT COALESCE(SUM(IF(direction = 'in', quantity, -quantity)), 0) FROM POS_supplier_empties
                                              WHERE organization_id = ? AND location_id = ? AND supplier_id = ? AND variant_id = ?", [$org, $loc, $supplierId, $variantId])->fetchColumn();
            if ($qty > $saldo) {
                throw ValidationException::field('quantity', sprintf('Bij %s staan maar %d stuks "%s" open. Vergeten een ontvangst in te geven?', $supplier['name'], max(0, $saldo), $item));
            }
        }
        $now = SystemClock::toDb($this->clock->now());
        $id = $this->db->transaction(function () use ($org, $loc, $userId, $supplierId, $variantId, $direction, $qty, $unit, $movedOn, $reference, $now): int {
            $this->db->query(
                'INSERT INTO POS_supplier_empties (organization_id, location_id, supplier_id, variant_id, direction, quantity, unit_cents, amount_cents, moved_on, reference, user_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$org, $loc, $supplierId, $variantId, $direction, $qty, $unit, $unit * $qty, $movedOn, $reference, $userId, $now],
            );
            $id = (int) $this->db->pdo()->lastInsertId();
            $this->audit->record($org, 'supplier.empties', $loc, $userId, null, 'supplier', $supplierId, ['direction' => $direction, 'variant_id' => $variantId, 'quantity' => $qty, 'unit_cents' => $unit]);

            return $id;
        });

        return ['id' => $id] + $this->overview($org, $loc);
    }

    /**
     * Saldo per leverancier en artikel, laatst gebruikte waarborg per stuk en recente bewegingen.
     *
     * @return array<string, mixed>
     */
    public function overview(int $org, int $loc, ?string $until = null): array
    {
        $until ??= '9999-12-31';
        $balances = array_map(static fn (array $r): array => [
            'supplier_id' => (int) $r['supplier_id'], 'supplier' => $r['supplier'], 'variant_id' => (int) $r['variant_id'], 'item' => $r['item'],
            'in_qty' => (int) $r['in_qty'], 'out_qty' => (int) $r['out_qty'], 'qty' => (int) $r['in_qty'] - (int) $r['out_qty'], 'cents' => (int) $r['cents'],
            'last_unit_cents' => (int) $r['last_unit'],
        ], $this->db->query(
            "SELECT e.supplier_id, s.name AS supplier, e.variant_id, TRIM(CONCAT(p.name, ' ', COALESCE(v.name, ''))) AS item,
                    SUM(IF(e.direction = 'in', e.quantity, 0)) in_qty, SUM(IF(e.direction = 'out', e.quantity, 0)) out_qty,
                    SUM(IF(e.direction = 'in', e.amount_cents, -e.amount_cents)) cents,
                    (SELECT x.unit_cents FROM POS_supplier_empties x WHERE x.organization_id = e.organization_id AND x.location_id = e.location_id
                        AND x.supplier_id = e.supplier_id AND x.variant_id = e.variant_id ORDER BY x.id DESC LIMIT 1) last_unit
               FROM POS_supplier_empties e
               JOIN POS_suppliers s ON s.organization_id = e.organization_id AND s.id = e.supplier_id
               JOIN POS_product_variants v ON v.organization_id = e.organization_id AND v.id = e.variant_id
               JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
              WHERE e.organization_id = ? AND e.location_id = ? AND e.moved_on <= ?
              GROUP BY e.supplier_id, s.name, e.variant_id, p.name, v.name ORDER BY s.name, item",
            [$org, $loc, $until],
        )->fetchAll());
        $recent = array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'moved_on' => $r['moved_on'], 'supplier' => $r['supplier'], 'item' => $r['item'], 'direction' => $r['direction'],
            'quantity' => (int) $r['quantity'], 'unit_cents' => (int) $r['unit_cents'], 'amount_cents' => (int) $r['amount_cents'], 'reference' => $r['reference'], 'by' => $r['by_name'],
        ], $this->db->query(
            "SELECT e.id, e.moved_on, s.name AS supplier, TRIM(CONCAT(p.name, ' ', COALESCE(v.name, ''))) AS item, e.direction, e.quantity, e.unit_cents, e.amount_cents, e.reference, u.display_name AS by_name
               FROM POS_supplier_empties e
               JOIN POS_suppliers s ON s.organization_id = e.organization_id AND s.id = e.supplier_id
               JOIN POS_product_variants v ON v.organization_id = e.organization_id AND v.id = e.variant_id
               JOIN POS_products p ON p.organization_id = v.organization_id AND p.id = v.product_id
               LEFT JOIN POS_users u ON u.organization_id = e.organization_id AND u.id = e.user_id
              WHERE e.organization_id = ? AND e.location_id = ? ORDER BY e.moved_on DESC, e.id DESC LIMIT 50",
            [$org, $loc],
        )->fetchAll());

        return ['balances' => $balances, 'total_cents' => array_sum(array_column($balances, 'cents')), 'recent' => $recent];
    }

    /** Tegoed bij leveranciers op een datum, over meerdere vestigingen (jaaroverzicht). */
    public function balanceOn(int $org, array $locationIds, string $date): int
    {
        if ($locationIds === []) {
            return 0;
        }

        return (int) $this->db->query(
            "SELECT COALESCE(SUM(IF(direction = 'in', amount_cents, -amount_cents)), 0) FROM POS_supplier_empties
              WHERE organization_id = ? AND location_id IN (" . implode(',', array_fill(0, count($locationIds), '?')) . ') AND moved_on <= ?',
            array_merge([$org], $locationIds, [$date]),
        )->fetchColumn();
    }
}
