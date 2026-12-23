<?php

declare(strict_types=1);

namespace App\Modules\Users;

use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\ValidationException;
use App\Modules\Club\ClubService;
use App\Modules\Access\AccessRepository;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationRepository;
use App\Services\Security\PasswordHasher;
use App\Services\Security\PinHasher;

/**
 * Use cases voor personeelsbeheer. Elke methode controleert autorisatie en schrijft audit.
 */
final class UserService
{
    public const MIN_PASSWORD_LENGTH = \App\Services\Security\PasswordPolicy::MIN_LENGTH;

    public function __construct(
        private Database $db,
        private UserRepository $users,
        private AccessRepository $access,
        private OrganizationRepository $organizations,
        private Authorizer $authz,
        private PasswordHasher $passwords,
        private PinHasher $pins,
        private AuditLogger $audit,
        private ClubService $club,
        private ?\App\Core\Clock\ClockInterface $clock = null,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(AuthContext $ctx, bool $includeArchived = false): array
    {
        $this->authz->require($ctx, Permission::USERS_VIEW);
        $users = $this->users->listForOrganization($ctx->organizationId, $includeArchived);
        // Sprint 18 (B3): wie de laatste 4 uur een PIN-blokkade had (en sindsdien niet opgeheven werd).
        $recent = [];
        foreach ($this->db->query(
            "SELECT subject_id, MAX(CASE WHEN action = 'auth.pin.locked' THEN occurred_at END) AS locked, MAX(CASE WHEN action <> 'auth.pin.locked' THEN occurred_at END) AS cleared
               FROM POS_audit_log WHERE organization_id = ? AND occurred_at >= ? AND subject_type = 'user'
                AND action IN ('auth.pin.locked', 'auth.pin.unlocked', 'auth.pin.succeeded', 'user.pin.set')
              GROUP BY subject_id",
            [$ctx->organizationId, \App\Core\Clock\SystemClock::toDb(($this->clock?->now() ?? new \DateTimeImmutable('now'))->modify('-' . max(\App\Modules\Auth\StaffAuth::PIN_LOCK_STEPS) . ' seconds'))],
        )->fetchAll() as $r) {
            if ($r['locked'] !== null && ($r['cleared'] === null || $r['cleared'] < $r['locked'])) {
                $recent[(int) $r['subject_id']] = true;
            }
        }
        foreach ($users as &$u) {
            $u['pin_locked_recently'] = isset($recent[(int) $u['id']]);
        }

        return $users;
    }

    /** Sprint 18 (B3): PIN-blokkade opheffen op alle toestellen (Beheer → Personeel). */
    public function unlockPin(AuthContext $ctx, int $userId, \App\Modules\Auth\StaffAuth $staff): void
    {
        $this->manageableTarget($ctx, $userId);
        $staff->unlock($ctx->organizationId, $userId, $ctx->userId);
    }

    /**
     * Sprint 13 (R2): verwijderen. Zonder historiek echt wissen; anders verbergen (uitgeschakeld,
     * afgemeld, weg uit de lijsten). @return string 'deleted' of 'archived'
     */
    public function remove(AuthContext $ctx, int $userId): string
    {
        $this->assertNotSelf($ctx, $userId, 'Je kunt jezelf niet verwijderen.');
        $this->manageableTarget($ctx, $userId);
        $this->assertNotLastOwner($ctx, $userId);
        if (!$this->users->hasHistory($ctx->organizationId, $userId)) {
            try {
                $this->users->hardDelete($ctx->organizationId, $userId);
                $this->audit->record($ctx->organizationId, 'user.deleted', null, $ctx->userId, null, 'user', $userId);

                return 'deleted';
            } catch (\PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
                // Toch ergens naar verwezen: verbergen.
            }
        }
        $this->users->archive($ctx->organizationId, $userId);
        $this->audit->record($ctx->organizationId, 'user.archived', null, $ctx->userId, null, 'user', $userId);

        return 'archived';
    }

    public function restore(AuthContext $ctx, int $userId): void
    {
        $this->manageableTarget($ctx, $userId);
        $this->users->unarchive($ctx->organizationId, $userId);
        $this->audit->record($ctx->organizationId, 'user.restored', null, $ctx->userId, null, 'user', $userId);
    }

    /**
     * @param array{display_name: string, full_name: ?string, email: ?string, password: ?string, pin: ?string, roles: list<array{location_id: int, role_id: int}>} $data
     */
    public function create(AuthContext $ctx, array $data): int
    {
        $this->authz->require($ctx, Permission::USERS_MANAGE);
        $assignments = $this->resolveAssignments($ctx, $data['roles']);
        $this->validateCredentials($data['email'], $data['password'], $data['pin']);
        if ($data['pin'] !== null) {
            PinHasher::assertAcceptableFor($data['pin'], $this->assignmentsElevated($ctx->organizationId, $assignments));
        }
        if ($data['email'] !== null && $this->users->emailInUse($data['email'])) {
            throw ValidationException::field('email', 'Dit e-mailadres is al in gebruik.');
        }

        return $this->db->transaction(function () use ($ctx, $data, $assignments): int {
            $id = $this->users->create(
                $ctx->organizationId,
                $data['display_name'],
                $data['full_name'],
                $data['email'],
                $data['password'] !== null ? $this->passwords->hash($data['password']) : null,
                $data['pin'] !== null ? $this->pins->hash($data['pin']) : null,
            );
            $this->access->replaceAssignments($ctx->organizationId, $id, $assignments, $ctx->userId);
            $this->audit->record($ctx->organizationId, 'user.created', null, $ctx->userId, null, 'user', $id, [
                'roles' => $this->describeAssignments($ctx->organizationId, $assignments),
                'backoffice_login' => $data['password'] !== null,
                'pos_pin' => $data['pin'] !== null,
            ]);

            return $id;
        });
    }

    public function updateProfile(AuthContext $ctx, int $userId, string $displayName, ?string $fullName, ?string $email): void
    {
        $target = $this->manageableTarget($ctx, $userId);
        if ($email !== null && $this->users->emailInUse($email, $userId)) {
            throw ValidationException::field('email', 'Dit e-mailadres is al in gebruik.');
        }
        if ($email === null && $target['password_hash'] !== null) {
            throw ValidationException::field('email', 'Een gebruiker met back-office-wachtwoord heeft een e-mailadres nodig.');
        }
        $this->users->updateProfile($ctx->organizationId, $userId, $displayName, $fullName, $email);
        $this->audit->record($ctx->organizationId, 'user.updated', null, $ctx->userId, null, 'user', $userId, [
            'display_name_changed' => $displayName !== $target['display_name'],
            'email_changed' => $email !== $target['email'],
        ]);
    }

    /** Sprint 9 (B4): einddatum zetten of weghalen. Geeft de einddatum in UTC terug. */
    public function setValidUntil(AuthContext $ctx, int $userId, ?string $date): ?string
    {
        $target = $this->manageableTarget($ctx, $userId);
        if ($userId === $ctx->userId) {
            throw ValidationException::field('valid_until', 'Je kunt geen einddatum op je eigen account zetten.');
        }
        $until = $date !== null ? $this->club->validUntilUtc($ctx->organizationId, $date) : null;
        $this->users->setValidUntil($ctx->organizationId, $userId, $until);
        $this->audit->record($ctx->organizationId, 'user.valid_until', null, $ctx->userId, null, 'user', $userId, ['from' => $target['valid_until'] ?? null, 'to' => $until]);

        return $until;
    }

    /** Wachtwoord instellen voor iemand anders (beheer). Alle sessies van die persoon vervallen. */
    public function setPassword(AuthContext $ctx, int $userId, ?string $password): void
    {
        $target = $this->manageableTarget($ctx, $userId);
        if ($password !== null) {
            if ($target['email'] === null) {
                throw ValidationException::field('password', 'Stel eerst een e-mailadres in.');
            }
            $this->assertPasswordStrength($password);
        }
        $this->users->setPasswordHash($ctx->organizationId, $userId, $password !== null ? $this->passwords->hash($password) : null);
        $this->audit->record($ctx->organizationId, $password !== null ? 'user.password.set' : 'user.password.removed', null, $ctx->userId, null, 'user', $userId);
    }

    /** Eigen wachtwoord wijzigen: vereist het huidige wachtwoord. */
    public function changeOwnPassword(AuthContext $ctx, string $current, string $new): void
    {
        $user = $this->users->find($ctx->organizationId, $ctx->userId);
        if ($user === null || $user['password_hash'] === null || !$this->passwords->verify($current, (string) $user['password_hash'])) {
            throw ValidationException::field('current_password', 'Huidig wachtwoord is onjuist.');
        }
        $this->assertPasswordStrength($new);
        $this->users->setPasswordHash($ctx->organizationId, $ctx->userId, $this->passwords->hash($new));
        $this->audit->record($ctx->organizationId, 'user.password.changed', null, $ctx->userId, null, 'user', $ctx->userId);
    }

    public function setPin(AuthContext $ctx, int $userId, ?string $pin): void
    {
        if ($userId !== $ctx->userId) {
            $this->manageableTarget($ctx, $userId);
        }
        if ($pin !== null) {
            // Sprint 18: eigenaars en managers een PIN van 6 cijfers.
            PinHasher::assertAcceptableFor($pin, $this->assignmentsElevated($ctx->organizationId, $this->access->assignments($ctx->organizationId, $userId)));
        }
        $this->users->setPinHash($ctx->organizationId, $userId, $pin !== null ? $this->pins->hash($pin) : null);
        $this->audit->record($ctx->organizationId, $pin !== null ? 'user.pin.set' : 'user.pin.removed', null, $ctx->userId, null, 'user', $userId);
    }

    /** @param list<array{location_id: int, role_id: int}> $roles */
    public function setRoles(AuthContext $ctx, int $userId, array $roles): void
    {
        $this->manageableTarget($ctx, $userId);
        $before = $this->access->assignments($ctx->organizationId, $userId);
        $after = $this->resolveAssignments($ctx, $roles);

        // Vestigingen die wegvallen: daar moet de beheerder ook users.manage hebben.
        foreach (array_diff_key($before, $after) as $locationId => $_) {
            $this->authz->require($ctx, Permission::USERS_MANAGE, $locationId);
        }
        $this->db->transaction(function () use ($ctx, $userId, $after, $before): void {
            $this->access->replaceAssignments($ctx->organizationId, $userId, $after, $ctx->userId);
            if ($this->access->countActiveOwners($ctx->organizationId) === 0) {
                throw HttpException::conflict('last_owner', 'Er moet minstens één actieve eigenaar blijven.');
            }
            $this->audit->record($ctx->organizationId, 'user.roles.changed', null, $ctx->userId, null, 'user', $userId, [
                'before' => $this->describeAssignments($ctx->organizationId, $before),
                'after' => $this->describeAssignments($ctx->organizationId, $after),
            ]);
        });
    }

    public function disable(AuthContext $ctx, int $userId): void
    {
        $this->assertNotSelf($ctx, $userId, 'Je kunt jezelf niet uitschakelen.');
        $this->manageableTarget($ctx, $userId);
        $this->assertNotLastOwner($ctx, $userId);
        $this->users->setStatus($ctx->organizationId, $userId, 'disabled');
        $this->audit->record($ctx->organizationId, 'user.disabled', null, $ctx->userId, null, 'user', $userId);
    }

    public function enable(AuthContext $ctx, int $userId): void
    {
        $target = $this->manageableTarget($ctx, $userId);
        if ($target['status'] === 'anonymized') {
            throw HttpException::conflict('user_anonymized', 'Een geanonimiseerde gebruiker kan niet opnieuw geactiveerd worden.');
        }
        $this->users->setStatus($ctx->organizationId, $userId, 'active');
        $this->audit->record($ctx->organizationId, 'user.enabled', null, $ctx->userId, null, 'user', $userId);
    }

    /** GDPR: persoonsgegevens wissen. Alleen voor wie organization.manage heeft (eigenaar). */
    public function anonymize(AuthContext $ctx, int $userId): void
    {
        $this->authz->require($ctx, Permission::ORGANIZATION_MANAGE);
        $this->assertNotSelf($ctx, $userId, 'Je kunt jezelf niet anonimiseren.');
        $this->manageableTarget($ctx, $userId);
        $this->assertNotLastOwner($ctx, $userId);
        $this->users->anonymize($ctx->organizationId, $userId);
        $this->audit->record($ctx->organizationId, 'user.anonymized', null, $ctx->userId, null, 'user', $userId);
    }

    /** @return array<string, mixed> */
    private function manageableTarget(AuthContext $ctx, int $userId): array
    {
        $target = $this->users->find($ctx->organizationId, $userId);
        if ($target === null || (bool) ($target['is_system'] ?? false)) {
            throw HttpException::notFound(); // ook voor gebruikers van een andere organisatie en technische (kiosk)
        }
        $targetPermissions = array_map(
            static fn (array $l): array => $l['permissions'],
            $this->access->locationsForUser($ctx->organizationId, $userId),
        );
        $this->authz->requireCanManageUser($ctx, $userId, $targetPermissions);

        return $target;
    }

    /**
     * @param list<array{location_id: int, role_id: int}> $roles
     * @return array<int, int> location_id => role_id
     */
    private function resolveAssignments(AuthContext $ctx, array $roles): array
    {
        $result = [];
        foreach ($roles as $i => $entry) {
            $locationId = $entry['location_id'];
            $location = $this->organizations->findLocation($ctx->organizationId, $locationId);
            if ($location === null) {
                throw ValidationException::field("roles.$i.location_id", 'Onbekende vestiging.');
            }
            if (isset($result[$locationId])) {
                throw ValidationException::field("roles.$i.location_id", 'Maximaal één rol per vestiging.');
            }
            $role = $this->access->findRole($ctx->organizationId, $entry['role_id']);
            if ($role === null) {
                throw ValidationException::field("roles.$i.role_id", 'Onbekende rol.');
            }
            $this->authz->requireCanAssignRole($ctx, $locationId, $this->access->rolePermissions($role['id']));
            $result[$locationId] = $role['id'];
        }

        return $result;
    }

    /**
     * @param array<int, int> $assignments location_id => role_id
     * @return array<string, string> location_id => rolcode (voor de audit-log)
     */
    private function describeAssignments(int $organizationId, array $assignments): array
    {
        $out = [];
        foreach ($assignments as $locationId => $roleId) {
            $out[(string) $locationId] = $this->access->findRole($organizationId, $roleId)['code'] ?? (string) $roleId;
        }

        return $out;
    }

    private function validateCredentials(?string $email, ?string $password, ?string $pin): void
    {
        if ($password !== null) {
            if ($email === null) {
                throw ValidationException::field('email', 'Een back-office-wachtwoord vereist een e-mailadres.');
            }
            $this->assertPasswordStrength($password);
        }
        if ($pin !== null) {
            PinHasher::assertAcceptable($pin);
        }
    }

    /** @param array<int, int> $assignments vestiging => rol */
    private function assignmentsElevated(int $org, array $assignments): bool
    {
        foreach ($assignments as $roleId) {
            $role = $this->access->findRole($org, (int) $roleId);
            if ($role !== null && in_array($role['code'], PinHasher::ELEVATED_ROLES, true)) {
                return true;
            }
        }

        return false;
    }

    private function assertPasswordStrength(string $password): void
    {
        \App\Services\Security\PasswordPolicy::assertStrong($password); // Sprint 18: ook geen veelgebruikt wachtwoord
    }

    private function assertNotSelf(AuthContext $ctx, int $userId, string $message): void
    {
        if ($ctx->userId === $userId) {
            throw HttpException::conflict('self_action', $message);
        }
    }

    private function assertNotLastOwner(AuthContext $ctx, int $userId): void
    {
        $isOwner = false;
        foreach ($this->access->locationsForUser($ctx->organizationId, $userId) as $location) {
            $isOwner = $isOwner || $location['role_code'] === 'owner';
        }
        if ($isOwner && $this->access->countActiveOwners($ctx->organizationId, $userId) === 0) {
            throw HttpException::conflict('last_owner', 'Er moet minstens één actieve eigenaar blijven.');
        }
    }
}
