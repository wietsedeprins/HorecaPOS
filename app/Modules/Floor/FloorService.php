<?php

declare(strict_types=1);

namespace App\Modules\Floor;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationRepository;

/**
 * Zaalplanbeheer in de back-office (zones, tafels), vestigingsinstellingen en afdelingen per keukenscherm.
 */
final class FloorService
{
    public function __construct(
        private Database $db,
        private FloorRepository $floor,
        private OrganizationRepository $organizations,
        private Authorizer $authz,
        private AuditLogger $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function view(AuthContext $ctx, int $locationId): array
    {
        $location = $this->location($ctx, $locationId, Permission::FLOOR_MANAGE);

        return [
            'location' => ['id' => (int) $location['id'], 'name' => $location['name'], 'business_day_starts_at' => substr((string) $location['business_day_starts_at'], 0, 5), 'staff_auto_lock_seconds' => (int) $location['staff_auto_lock_seconds']],
            'areas' => $this->floor->areas($ctx->organizationId, $locationId),
            'tables' => $this->floor->tables($ctx->organizationId, $locationId),
        ];
    }

    /** @param array<string, mixed> $data */
    public function saveArea(AuthContext $ctx, ?int $id, array $data): int
    {
        $in = new Input($data);
        $locationId = $in->int('location_id', $id === null, 1);
        $name = (string) $in->string('name', true, 40);
        $sort = $in->int('sort_order', false, 0, 65535) ?? 0;
        $active = !array_key_exists('is_active', $data) || $data['is_active'] === true;
        $in->validate();
        if ($id !== null) {
            $area = $this->floor->findArea($ctx->organizationId, $id) ?? throw HttpException::notFound();
            $locationId = (int) $area['location_id'];
        }
        $this->location($ctx, (int) $locationId, Permission::FLOOR_MANAGE);
        if ($this->floor->areaNameTaken((int) $locationId, $name, $id)) {
            throw ValidationException::field('name', 'Deze zone bestaat al.');
        }
        if ($id !== null && !$active && $this->floor->areaHasOpenOrders($ctx->organizationId, $id)) {
            throw HttpException::conflict('open_orders', 'In deze zone lopen nog bestellingen.');
        }

        return $this->db->transaction(function () use ($ctx, $id, $locationId, $name, $sort, $active): int {
            if ($id === null) {
                $id = $this->floor->createArea($ctx->organizationId, (int) $locationId, $name, $sort);
            } else {
                $this->floor->updateArea($ctx->organizationId, $id, $name, $sort, $active);
            }
            $this->audit->record($ctx->organizationId, 'floor.area.saved', (int) $locationId, $ctx->userId, null, 'floor_area', $id, ['name' => $name, 'active' => $active]);

            return $id;
        });
    }

    /** @param array<string, mixed> $data */
    public function saveTable(AuthContext $ctx, ?int $id, array $data): int
    {
        $in = new Input($data);
        $areaId = $in->int('floor_area_id', true, 1);
        $name = (string) $in->string('name', true, 40);
        $seats = $in->int('seats', false, 1, 99) ?? 4;
        $sort = $in->int('sort_order', false, 0, 65535) ?? 0;
        $active = !array_key_exists('is_active', $data) || $data['is_active'] === true;
        $in->validate();
        $area = $this->floor->findArea($ctx->organizationId, (int) $areaId);
        if ($area === null) {
            throw ValidationException::field('floor_area_id', 'Onbekende zone.');
        }
        $locationId = (int) $area['location_id'];
        $this->location($ctx, $locationId, Permission::FLOOR_MANAGE);
        if ($id !== null) {
            $table = $this->floor->findTable($ctx->organizationId, $id) ?? throw HttpException::notFound();
            if ((int) $table['location_id'] !== $locationId) {
                throw ValidationException::field('floor_area_id', 'Een tafel kan niet naar een andere vestiging.');
            }
            if (!$active && $this->floor->tableHasOpenOrder($ctx->organizationId, $id)) {
                throw HttpException::conflict('open_orders', 'Aan deze tafel loopt nog een bestelling.');
            }
        }
        if ($this->floor->tableNameTaken($locationId, $name, $id)) {
            throw ValidationException::field('name', 'Deze tafelnaam bestaat al in deze vestiging.');
        }

        return $this->db->transaction(function () use ($ctx, $id, $locationId, $areaId, $name, $seats, $sort, $active): int {
            if ($id === null) {
                $id = $this->floor->createTable($ctx->organizationId, $locationId, (int) $areaId, $name, $seats, $sort);
            } else {
                $this->floor->updateTable($ctx->organizationId, $id, (int) $areaId, $name, $seats, $sort, $active);
            }
            $this->audit->record($ctx->organizationId, 'floor.table.saved', $locationId, $ctx->userId, null, 'table', $id, ['name' => $name, 'active' => $active]);

            return $id;
        });
    }

    /**
     * Snel tafels aanmaken: bv. 1 t/m 20 (bestaande namen worden overgeslagen).
     *
     * @param array<string, mixed> $data
     * @return array{created: int, skipped: int}
     */
    public function bulkTables(AuthContext $ctx, array $data): array
    {
        $in = new Input($data);
        $areaId = $in->int('floor_area_id', true, 1);
        $from = $in->int('from', true, 0, 9999);
        $to = $in->int('to', true, 0, 9999);
        $prefix = $in->string('prefix', false, 10) ?? '';
        $seats = $in->int('seats', false, 1, 99) ?? 4;
        $in->validate();
        if ($to < $from || $to - $from > 199) {
            throw ValidationException::field('to', 'Maximaal 200 tafels per keer, "tot" ≥ "van".');
        }
        $area = $this->floor->findArea($ctx->organizationId, (int) $areaId) ?? throw ValidationException::field('floor_area_id', 'Onbekende zone.');
        $locationId = (int) $area['location_id'];
        $this->location($ctx, $locationId, Permission::FLOOR_MANAGE);

        return $this->db->transaction(function () use ($ctx, $locationId, $areaId, $from, $to, $prefix, $seats): array {
            $created = 0;
            $skipped = 0;
            for ($n = $from; $n <= $to; $n++) {
                $name = $prefix . $n;
                if ($this->floor->tableNameTaken($locationId, $name, null)) {
                    $skipped++;
                    continue;
                }
                $this->floor->createTable($ctx->organizationId, $locationId, (int) $areaId, $name, $seats, $n);
                $created++;
            }
            $this->audit->record($ctx->organizationId, 'floor.tables.bulk_created', $locationId, $ctx->userId, null, 'floor_area', (int) $areaId, ['created' => $created, 'skipped' => $skipped]);

            return ['created' => $created, 'skipped' => $skipped];
        });
    }

    /** @param array<string, mixed> $data */
    public function saveLocationSettings(AuthContext $ctx, int $locationId, array $data): void
    {
        $location = $this->location($ctx, $locationId, Permission::ORGANIZATION_MANAGE);
        $in = new Input($data);
        $start = $in->string('business_day_starts_at', true, 5);
        $autoLock = $in->int('staff_auto_lock_seconds', false, 10, 3600) ?? (int) $location['staff_auto_lock_seconds'];
        if ($start !== null && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start)) {
            $in->addError('business_day_starts_at', 'Tijd als UU:MM, bv. 05:00.');
        }
        $in->validate();
        $this->organizations->updateLocationSettings($ctx->organizationId, $locationId, $start . ':00', $autoLock);
        $this->audit->record($ctx->organizationId, 'location.settings.updated', $locationId, $ctx->userId, null, 'location', $locationId, [
            'business_day_starts_at' => $start, 'staff_auto_lock_seconds' => $autoLock,
        ]);
    }

    /** @param list<mixed> $areaIds */
    public function setDeviceAreas(AuthContext $ctx, int $deviceId, array $areaIds): void
    {
        $device = $this->floor->findDevice($ctx->organizationId, $deviceId) ?? throw HttpException::notFound();
        $this->authz->require($ctx, Permission::DEVICES_MANAGE, (int) $device['location_id']);
        if ($device['type'] !== 'kds') {
            throw ValidationException::field('area_ids', 'Alleen keukenschermen (KDS) tonen afdelingen.');
        }
        $ids = [];
        foreach ($areaIds as $i => $areaId) {
            if (!is_int($areaId) || !$this->floor->productionAreaExists($ctx->organizationId, $areaId)) {
                throw ValidationException::field("area_ids.$i", 'Onbekende afdeling.');
            }
            $ids[$areaId] = $areaId;
        }
        $this->db->transaction(function () use ($ctx, $deviceId, $device, $ids): void {
            $this->floor->setDeviceAreas($ctx->organizationId, $deviceId, array_values($ids));
            $this->audit->record($ctx->organizationId, 'device.areas.updated', (int) $device['location_id'], $ctx->userId, null, 'device', $deviceId, ['areas' => array_values($ids)]);
        });
    }

    /** @return array<string, mixed> */
    private function location(AuthContext $ctx, int $locationId, string $permission): array
    {
        $location = $this->organizations->findLocation($ctx->organizationId, $locationId);
        if ($location === null) {
            throw HttpException::notFound();
        }
        $this->authz->require($ctx, $permission, $locationId);

        return $location;
    }
}
