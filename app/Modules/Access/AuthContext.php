<?php

declare(strict_types=1);

namespace App\Modules\Access;

/**
 * Wie is aangemeld en wat mag die persoon, per vestiging. Wordt per request opgebouwd
 * (rechten worden dus niet in de sessie bewaard en zijn meteen actueel).
 */
final class AuthContext
{
    /**
     * @param array<int, array{role_id: int, role_code: string, role_name: string, permissions: list<string>}> $locations
     */
    public function __construct(
        public readonly int $userId,
        public readonly int $organizationId,
        public readonly string $displayName,
        public readonly ?string $email,
        public readonly array $locations,
    ) {
    }

    /** Recht op een specifieke vestiging, of (zonder vestiging) op minstens één vestiging. */
    public function can(string $permission, ?int $locationId = null): bool
    {
        if ($locationId !== null) {
            return in_array($permission, $this->locations[$locationId]['permissions'] ?? [], true);
        }
        foreach ($this->locations as $location) {
            if (in_array($permission, $location['permissions'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function permissionsAt(int $locationId): array
    {
        return $this->locations[$locationId]['permissions'] ?? [];
    }

    /** @return list<int> vestigingen waar dit recht geldt */
    public function locationsWith(string $permission): array
    {
        $ids = [];
        foreach ($this->locations as $id => $location) {
            if (in_array($permission, $location['permissions'], true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function isOwner(): bool
    {
        foreach ($this->locations as $location) {
            if ($location['role_code'] === 'owner') {
                return true;
            }
        }

        return false;
    }
}
