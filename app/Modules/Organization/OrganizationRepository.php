<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Database\Database;

final class OrganizationRepository
{
    public function __construct(private Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $row = $this->db->query('SELECT id, name, legal_name, vat_number, country_code, default_locale, timezone, status FROM POS_organizations WHERE id = ?', [$id])->fetch();

        return $row === false ? null : $row;
    }

    public function updateLocationSettings(int $organizationId, int $locationId, string $businessDayStartsAt, int $autoLockSeconds): void
    {
        $this->db->query(
            'UPDATE POS_locations SET business_day_starts_at = ?, staff_auto_lock_seconds = ? WHERE organization_id = ? AND id = ?',
            [$businessDayStartsAt, $autoLockSeconds, $organizationId, $locationId],
        );
    }

    public function isActive(int $id): bool
    {
        return $this->db->query("SELECT 1 FROM POS_organizations WHERE id = ? AND status = 'active'", [$id])->fetchColumn() !== false;
    }

    /** @return array<string, mixed>|null */
    public function findLocation(int $organizationId, int $locationId): ?array
    {
        $row = $this->db->query(
            'SELECT id, organization_id, name, street, postal_code, city, timezone, currency, staff_auto_lock_seconds, business_day_starts_at, status FROM POS_locations WHERE organization_id = ? AND id = ?',
            [$organizationId, $locationId],
        )->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function locations(int $organizationId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->query(
            "SELECT id, name, street, postal_code, city, timezone, currency, staff_auto_lock_seconds, business_day_starts_at, status
               FROM POS_locations WHERE organization_id = ? AND id IN ($placeholders) ORDER BY name",
            array_merge([$organizationId], array_map('intval', $ids)),
        )->fetchAll();

        return array_map(static function (array $r): array {
            $r['id'] = (int) $r['id'];
            $r['staff_auto_lock_seconds'] = (int) $r['staff_auto_lock_seconds'];

            return $r;
        }, $rows);
    }
}
