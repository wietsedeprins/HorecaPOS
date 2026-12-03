<?php

declare(strict_types=1);

namespace App\Modules\Access;

use App\Core\Database\Database;

final class AccessRepository
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Rol en rechten van een gebruiker per (actieve) vestiging.
     *
     * @return array<int, array{role_id: int, role_code: string, role_name: string, permissions: list<string>}>
     */
    /** Sprint 17: wat in een gesloten vestiging nog mag (alleen lezen). */
    public const CLOSED_LOCATION_PERMISSIONS = [Permission::BACKOFFICE_ACCESS, Permission::REPORTS_VIEW, Permission::AUDIT_VIEW, Permission::ORGANIZATION_MANAGE];

    public function locationsForUser(int $organizationId, int $userId): array
    {
        $rows = $this->db->query(
            "SELECT ulr.location_id, r.id AS role_id, r.code, r.name, rp.permission, l.status AS location_status
               FROM POS_user_location_roles ulr
               JOIN POS_roles r ON r.organization_id = ulr.organization_id AND r.id = ulr.role_id
               JOIN POS_locations l ON l.organization_id = ulr.organization_id AND l.id = ulr.location_id
               LEFT JOIN POS_role_permissions rp ON rp.role_id = r.id
              WHERE ulr.organization_id = ? AND ulr.user_id = ?",
            [$organizationId, $userId],
        )->fetchAll();

        $result = [];
        foreach ($rows as $row) {
            $locationId = (int) $row['location_id'];
            $result[$locationId] ??= [
                'role_id' => (int) $row['role_id'],
                'role_code' => (string) $row['code'],
                'role_name' => (string) $row['name'],
                'permissions' => [],
                'closed' => $row['location_status'] !== 'active',
            ];
            // Sprint 17: een gesloten vestiging is alleen nog te lezen (rapporten, journaal, audit-log).
            if ($row['location_status'] !== 'active' && !in_array((string) $row['permission'], self::CLOSED_LOCATION_PERMISSIONS, true)) {
                continue;
            }
            if ($row['permission'] !== null && Permission::exists((string) $row['permission'])) {
                $result[$locationId]['permissions'][] = (string) $row['permission'];
            }
        }
        ksort($result);

        return $result;
    }

    /** @return array{id: int, organization_id: int, code: string, name: string, is_system: bool}|null */
    public function findRole(int $organizationId, int $roleId): ?array
    {
        $row = $this->db->query('SELECT id, organization_id, code, name, is_system FROM POS_roles WHERE organization_id = ? AND id = ?', [$organizationId, $roleId])->fetch();

        return $row === false ? null : [
            'id' => (int) $row['id'], 'organization_id' => (int) $row['organization_id'],
            'code' => (string) $row['code'], 'name' => (string) $row['name'], 'is_system' => (bool) $row['is_system'],
        ];
    }

    public function findRoleIdByCode(int $organizationId, string $code): ?int
    {
        $id = $this->db->query('SELECT id FROM POS_roles WHERE organization_id = ? AND code = ?', [$organizationId, $code])->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @return list<string> */
    public function rolePermissions(int $roleId): array
    {
        $perms = $this->db->query('SELECT permission FROM POS_role_permissions WHERE role_id = ? ORDER BY permission', [$roleId])->fetchAll(\PDO::FETCH_COLUMN);

        return array_values(array_filter(array_map('strval', $perms), [Permission::class, 'exists']));
    }

    /** @return list<array{id: int, code: string, name: string, is_system: bool, permissions: list<string>}> */
    public function listRoles(int $organizationId): array
    {
        $rows = $this->db->query(
            'SELECT r.id, r.code, r.name, r.is_system, rp.permission
               FROM POS_roles r LEFT JOIN POS_role_permissions rp ON rp.role_id = r.id
              WHERE r.organization_id = ? ORDER BY r.is_system DESC, r.id, rp.permission',
            [$organizationId],
        )->fetchAll();
        $roles = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $roles[$id] ??= ['id' => $id, 'code' => (string) $row['code'], 'name' => (string) $row['name'], 'is_system' => (bool) $row['is_system'], 'permissions' => []];
            if ($row['permission'] !== null && Permission::exists((string) $row['permission'])) {
                $roles[$id]['permissions'][] = (string) $row['permission'];
            }
        }

        return array_values($roles);
    }

    public function createRole(int $organizationId, string $code, string $name, bool $isSystem = false): int
    {
        $this->db->query('INSERT INTO POS_roles (organization_id, code, name, is_system) VALUES (?, ?, ?, ?)', [$organizationId, $code, $name, $isSystem ? 1 : 0]);

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function renameRole(int $organizationId, int $roleId, string $name): void
    {
        $this->db->query('UPDATE POS_roles SET name = ? WHERE organization_id = ? AND id = ?', [$name, $organizationId, $roleId]);
    }

    /** @param list<string> $permissions */
    public function setRolePermissions(int $roleId, array $permissions): void
    {
        $this->db->transaction(function () use ($roleId, $permissions): void {
            $this->db->query('DELETE FROM POS_role_permissions WHERE role_id = ?', [$roleId]);
            foreach (array_unique($permissions) as $permission) {
                $this->db->query('INSERT INTO POS_role_permissions (role_id, permission) VALUES (?, ?)', [$roleId, $permission]);
            }
        });
    }

    /** @return array<int, int> location_id => role_id */
    public function assignments(int $organizationId, int $userId): array
    {
        $rows = $this->db->query('SELECT location_id, role_id FROM POS_user_location_roles WHERE organization_id = ? AND user_id = ?', [$organizationId, $userId])->fetchAll();
        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['location_id']] = (int) $row['role_id'];
        }

        return $map;
    }

    /** @param array<int, int> $assignments location_id => role_id */
    public function replaceAssignments(int $organizationId, int $userId, array $assignments, ?int $actorUserId): void
    {
        $this->db->transaction(function () use ($organizationId, $userId, $assignments, $actorUserId): void {
            $this->db->query('DELETE FROM POS_user_location_roles WHERE organization_id = ? AND user_id = ?', [$organizationId, $userId]);
            foreach ($assignments as $locationId => $roleId) {
                $this->db->query(
                    'INSERT INTO POS_user_location_roles (organization_id, user_id, location_id, role_id, created_by_user_id) VALUES (?, ?, ?, ?, ?)',
                    [$organizationId, $userId, $locationId, $roleId, $actorUserId],
                );
            }
        });
    }

    /** Aantal actieve gebruikers met de rol "owner", optioneel zonder één gebruiker. */
    public function countActiveOwners(int $organizationId, ?int $excludingUserId = null): int
    {
        return (int) $this->db->query(
            "SELECT COUNT(DISTINCT u.id)
               FROM POS_users u
               JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id
               JOIN POS_roles r ON r.organization_id = ulr.organization_id AND r.id = ulr.role_id AND r.code = 'owner'
              WHERE u.organization_id = ? AND u.status = 'active' AND u.id <> ?",
            [$organizationId, $excludingUserId ?? 0],
        )->fetchColumn();
    }
}
