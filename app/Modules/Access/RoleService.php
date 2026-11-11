<?php

declare(strict_types=1);

namespace App\Modules\Access;

use App\Core\Http\HttpException;
use App\Core\Http\ValidationException;
use App\Modules\Audit\AuditLogger;

final class RoleService
{
    public function __construct(
        private AccessRepository $access,
        private Authorizer $authz,
        private AuditLogger $audit,
    ) {
    }

    /** @return array{roles: list<array<string, mixed>>, permissions: array<string, string>} */
    public function list(AuthContext $ctx): array
    {
        $this->authz->require($ctx, Permission::USERS_VIEW);

        return ['roles' => $this->access->listRoles($ctx->organizationId), 'permissions' => Permission::catalog()];
    }

    /** @param list<string> $permissions */
    public function create(AuthContext $ctx, string $code, string $name, array $permissions): int
    {
        $this->authz->require($ctx, Permission::ROLES_MANAGE);
        if (!preg_match('/^[a-z][a-z0-9_]{1,31}$/', $code)) {
            throw ValidationException::field('code', 'Gebruik 2-32 kleine letters, cijfers of _ (begin met een letter).');
        }
        if ($this->access->findRoleIdByCode($ctx->organizationId, $code) !== null) {
            throw ValidationException::field('code', 'Deze code bestaat al.');
        }
        $permissions = $this->checkedPermissions($ctx, $permissions);
        $id = $this->access->createRole($ctx->organizationId, $code, $name);
        $this->access->setRolePermissions($id, $permissions);
        $this->audit->record($ctx->organizationId, 'role.created', null, $ctx->userId, null, 'role', $id, ['code' => $code, 'permissions' => $permissions]);

        return $id;
    }

    /** @param list<string> $permissions */
    public function update(AuthContext $ctx, int $roleId, string $name, array $permissions): void
    {
        $this->authz->require($ctx, Permission::ROLES_MANAGE);
        $role = $this->access->findRole($ctx->organizationId, $roleId);
        if ($role === null) {
            throw HttpException::notFound();
        }
        if ($role['code'] === 'owner') {
            throw HttpException::conflict('owner_role_locked', 'De rol Eigenaar heeft altijd alle rechten en kan niet gewijzigd worden.');
        }
        $permissions = $this->checkedPermissions($ctx, $permissions);
        $before = $this->access->rolePermissions($roleId);
        $this->access->renameRole($ctx->organizationId, $roleId, $name);
        $this->access->setRolePermissions($roleId, $permissions);
        $this->audit->record($ctx->organizationId, 'role.updated', null, $ctx->userId, null, 'role', $roleId, [
            'added' => array_values(array_diff($permissions, $before)),
            'removed' => array_values(array_diff($before, $permissions)),
        ]);
    }

    /**
     * Alleen bestaande rechten, en geen rechten die de beheerder zelf niet heeft.
     *
     * @param list<string> $permissions
     * @return list<string>
     */
    private function checkedPermissions(AuthContext $ctx, array $permissions): array
    {
        $permissions = array_values(array_unique($permissions));
        foreach ($permissions as $permission) {
            if (!Permission::exists($permission)) {
                throw ValidationException::field('permissions', 'Onbekend recht: ' . $permission);
            }
            if (!$ctx->can($permission)) {
                throw HttpException::forbidden('Je kunt geen rechten toekennen die je zelf niet hebt.');
            }
        }
        sort($permissions);

        return $permissions;
    }
}
