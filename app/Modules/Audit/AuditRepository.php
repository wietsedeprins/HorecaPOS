<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Core\Database\Database;

final class AuditRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Nieuwste eerst. Toont organisatiebrede gebeurtenissen en die van de opgegeven vestigingen.
     *
     * @param list<int> $locationIds
     * @return list<array<string, mixed>>
     */
    public function list(int $organizationId, array $locationIds, ?int $beforeId, int $limit): array
    {
        $params = [$organizationId];
        $locationFilter = 'a.location_id IS NULL';
        if ($locationIds !== []) {
            $locationFilter .= ' OR a.location_id IN (' . implode(',', array_fill(0, count($locationIds), '?')) . ')';
            $params = array_merge($params, $locationIds);
        }
        $sql = "SELECT a.id, a.occurred_at, a.location_id, a.action, a.subject_type, a.subject_id, a.details,
                       a.actor_user_id, u.display_name AS actor_name, a.actor_device_id, d.name AS device_name
                  FROM POS_audit_log a
                  LEFT JOIN POS_users u ON u.organization_id = a.organization_id AND u.id = a.actor_user_id
                  LEFT JOIN POS_devices d ON d.organization_id = a.organization_id AND d.id = a.actor_device_id
                 WHERE a.organization_id = ? AND ($locationFilter)";
        if ($beforeId !== null) {
            $sql .= ' AND a.id < ?';
            $params[] = $beforeId;
        }
        $sql .= ' ORDER BY a.id DESC LIMIT ' . max(1, min(200, $limit));

        return array_map(static function (array $r): array {
            $r['id'] = (int) $r['id'];
            $r['details'] = $r['details'] !== null ? json_decode((string) $r['details'], true) : null;

            return $r;
        }, $this->db->query($sql, $params)->fetchAll());
    }
}
