<?php

declare(strict_types=1);

namespace App\Modules\Floor;

use App\Core\Database\Database;

final class FloorRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function areas(int $org, int $locationId): array
    {
        return array_map(static fn (array $a): array => ['id' => (int) $a['id'], 'name' => $a['name'], 'sort_order' => (int) $a['sort_order'], 'is_active' => (bool) $a['is_active']],
            $this->db->query('SELECT id, name, sort_order, is_active FROM POS_floor_areas WHERE organization_id = ? AND location_id = ? ORDER BY sort_order, name', [$org, $locationId])->fetchAll());
    }

    /** @return list<array<string, mixed>> */
    public function tables(int $org, int $locationId): array
    {
        return array_map(static fn (array $t): array => [
            'id' => (int) $t['id'], 'floor_area_id' => (int) $t['floor_area_id'], 'name' => $t['name'], 'seats' => (int) $t['seats'],
            'sort_order' => (int) $t['sort_order'], 'is_active' => (bool) $t['is_active'],
        ], $this->db->query('SELECT id, floor_area_id, name, seats, sort_order, is_active FROM POS_tables WHERE organization_id = ? AND location_id = ? ORDER BY sort_order, name', [$org, $locationId])->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function findArea(int $org, int $id): ?array
    {
        $row = $this->db->query('SELECT id, location_id, name FROM POS_floor_areas WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    public function findTable(int $org, int $id): ?array
    {
        $row = $this->db->query('SELECT id, location_id, floor_area_id, name FROM POS_tables WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $row === false ? null : $row;
    }

    public function areaNameTaken(int $locationId, string $name, ?int $exceptId): bool
    {
        return $this->db->query('SELECT 1 FROM POS_floor_areas WHERE location_id = ? AND name = ? AND id <> ?', [$locationId, $name, $exceptId ?? 0])->fetchColumn() !== false;
    }

    public function tableNameTaken(int $locationId, string $name, ?int $exceptId): bool
    {
        return $this->db->query('SELECT 1 FROM POS_tables WHERE location_id = ? AND name = ? AND id <> ?', [$locationId, $name, $exceptId ?? 0])->fetchColumn() !== false;
    }

    public function createArea(int $org, int $locationId, string $name, int $sort): int
    {
        $this->db->query('INSERT INTO POS_floor_areas (organization_id, location_id, name, sort_order) VALUES (?, ?, ?, ?)', [$org, $locationId, $name, $sort]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updateArea(int $org, int $id, string $name, int $sort, bool $active): void
    {
        $this->db->query('UPDATE POS_floor_areas SET name = ?, sort_order = ?, is_active = ? WHERE organization_id = ? AND id = ?', [$name, $sort, $active, $org, $id]);
    }

    public function createTable(int $org, int $locationId, int $areaId, string $name, int $seats, int $sort): int
    {
        $this->db->query('INSERT INTO POS_tables (organization_id, location_id, floor_area_id, name, seats, sort_order) VALUES (?, ?, ?, ?, ?, ?)', [$org, $locationId, $areaId, $name, $seats, $sort]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updateTable(int $org, int $id, int $areaId, string $name, int $seats, int $sort, bool $active): void
    {
        $this->db->query('UPDATE POS_tables SET floor_area_id = ?, name = ?, seats = ?, sort_order = ?, is_active = ? WHERE organization_id = ? AND id = ?', [$areaId, $name, $seats, $sort, $active, $org, $id]);
    }

    public function tableHasOpenOrder(int $org, int $tableId): bool
    {
        return $this->db->query("SELECT 1 FROM POS_orders WHERE organization_id = ? AND table_id = ? AND status = 'open'", [$org, $tableId])->fetchColumn() !== false;
    }

    public function areaHasOpenOrders(int $org, int $areaId): bool
    {
        return $this->db->query("SELECT 1 FROM POS_orders o JOIN POS_tables t ON t.organization_id = o.organization_id AND t.id = o.table_id WHERE o.organization_id = ? AND t.floor_area_id = ? AND o.status = 'open' LIMIT 1", [$org, $areaId])->fetchColumn() !== false;
    }

    /** @return array<string, mixed>|null */
    public function findDevice(int $org, int $id): ?array
    {
        $row = $this->db->query('SELECT id, location_id, type FROM POS_devices WHERE organization_id = ? AND id = ?', [$org, $id])->fetch();

        return $row === false ? null : $row;
    }

    public function productionAreaExists(int $org, int $id): bool
    {
        return $this->db->query('SELECT 1 FROM POS_production_areas WHERE organization_id = ? AND id = ?', [$org, $id])->fetchColumn() !== false;
    }

    /** @param list<int> $areaIds */
    public function setDeviceAreas(int $org, int $deviceId, array $areaIds): void
    {
        $this->db->query('DELETE FROM POS_device_production_areas WHERE organization_id = ? AND device_id = ?', [$org, $deviceId]);
        foreach ($areaIds as $areaId) {
            $this->db->query('INSERT INTO POS_device_production_areas (organization_id, device_id, production_area_id) VALUES (?, ?, ?)', [$org, $deviceId, $areaId]);
        }
    }

    /** @return list<array{id: int, name: string}> */
    public function productionAreas(int $org): array
    {
        return array_map(static fn (array $a): array => ['id' => (int) $a['id'], 'name' => $a['name']],
            $this->db->query('SELECT id, name FROM POS_production_areas WHERE organization_id = ? AND is_active = 1 ORDER BY sort_order, name', [$org])->fetchAll());
    }

    /** @return list<int> */
    public function deviceAreas(int $org, int $deviceId): array
    {
        return array_map('intval', $this->db->query('SELECT production_area_id FROM POS_device_production_areas WHERE organization_id = ? AND device_id = ?', [$org, $deviceId])->fetchAll(\PDO::FETCH_COLUMN));
    }
}
