<?php

declare(strict_types=1);

namespace App\Modules\Access;

use App\Core\Http\HttpException;

/**
 * Autorisatieregels, inclusief bescherming tegen privilege-escalatie:
 * - een rol toekennen op vestiging V mag alleen met users.manage op V, en alleen als alle
 *   rechten van die rol ook rechten van de beheerder op V zijn;
 * - een gebruiker beheren mag alleen als de beheerder users.manage heeft op elke vestiging van
 *   die gebruiker en daar minstens dezelfde rechten heeft (een manager kan dus geen eigenaar wijzigen).
 */
final class Authorizer
{
    /** @throws HttpException 403 */
    public function require(AuthContext $ctx, string $permission, ?int $locationId = null): void
    {
        if (!$ctx->can($permission, $locationId)) {
            throw HttpException::forbidden('Je hebt geen recht om deze actie uit te voeren.');
        }
    }

    /** @param list<string> $rolePermissions */
    public function canAssignRole(AuthContext $ctx, int $locationId, array $rolePermissions): bool
    {
        if (!$ctx->can(Permission::USERS_MANAGE, $locationId)) {
            return false;
        }

        return array_diff($rolePermissions, $ctx->permissionsAt($locationId)) === [];
    }

    /** @param list<string> $rolePermissions */
    public function requireCanAssignRole(AuthContext $ctx, int $locationId, array $rolePermissions): void
    {
        if (!$this->canAssignRole($ctx, $locationId, $rolePermissions)) {
            throw HttpException::forbidden('Je kunt deze rol op deze vestiging niet toekennen.');
        }
    }

    /**
     * @param array<int, list<string>> $targetPermissionsByLocation location_id => rechten van de doelgebruiker
     */
    public function canManageUser(AuthContext $ctx, int $targetUserId, array $targetPermissionsByLocation): bool
    {
        if ($targetPermissionsByLocation === []) {
            return $ctx->can(Permission::USERS_MANAGE);
        }
        foreach ($targetPermissionsByLocation as $locationId => $permissions) {
            if (!$ctx->can(Permission::USERS_MANAGE, $locationId)) {
                return false;
            }
            if (array_diff($permissions, $ctx->permissionsAt($locationId)) !== []) {
                return false;
            }
        }

        return true;
    }

    /** @param array<int, list<string>> $targetPermissionsByLocation */
    public function requireCanManageUser(AuthContext $ctx, int $targetUserId, array $targetPermissionsByLocation): void
    {
        if (!$this->canManageUser($ctx, $targetUserId, $targetPermissionsByLocation)) {
            throw HttpException::forbidden('Je kunt deze gebruiker niet beheren.');
        }
    }
}
