<?php

declare(strict_types=1);

namespace App\Modules\Users;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Database\Database;

/**
 * Alle SQL voor POS_users. Altijd gefilterd op organization_id (tenant-isolatie).
 */
final class UserRepository
{
    private const COLUMNS = 'id, organization_id, display_name, full_name, email, password_hash, pin_hash, session_version, status, last_login_at, created_at';

    public function __construct(
        private Database $db,
        private ClockInterface $clock,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function find(int $organizationId, int $id): ?array
    {
        $row = $this->db->query('SELECT ' . self::COLUMNS . ' FROM POS_users WHERE organization_id = ? AND id = ?', [$organizationId, $id])->fetch();

        return $row === false ? null : $row;
    }

    /** Opzoeken op e-mail (globaal uniek, zie beslissing B2). @return array<string, mixed>|null */
    public function findByEmail(string $email): ?array
    {
        $row = $this->db->query('SELECT ' . self::COLUMNS . ' FROM POS_users WHERE email = ?', [mb_strtolower($email)])->fetch();

        return $row === false ? null : $row;
    }

    public function emailInUse(string $email, ?int $exceptUserId = null): bool
    {
        return (bool) $this->db->query('SELECT 1 FROM POS_users WHERE email = ? AND id <> ?', [mb_strtolower($email), $exceptUserId ?? 0])->fetchColumn();
    }

    /** @return list<array<string, mixed>> zonder hashes */
    public function listForOrganization(int $organizationId): array
    {
        $users = $this->db->query(
            "SELECT id, display_name, full_name, email, status, last_login_at, created_at,
                    password_hash IS NOT NULL AS has_password, pin_hash IS NOT NULL AS has_pin
               FROM POS_users WHERE organization_id = ? AND status <> 'anonymized' ORDER BY display_name, id",
            [$organizationId],
        )->fetchAll();
        $assignments = $this->db->query(
            'SELECT ulr.user_id, ulr.location_id, r.id AS role_id, r.code, r.name
               FROM POS_user_location_roles ulr JOIN POS_roles r ON r.organization_id = ulr.organization_id AND r.id = ulr.role_id
              WHERE ulr.organization_id = ?',
            [$organizationId],
        )->fetchAll();
        $byUser = [];
        foreach ($assignments as $a) {
            $byUser[(int) $a['user_id']][] = ['location_id' => (int) $a['location_id'], 'role_id' => (int) $a['role_id'], 'role_code' => $a['code'], 'role_name' => $a['name']];
        }

        return array_map(static fn (array $u): array => [
            'id' => (int) $u['id'],
            'display_name' => $u['display_name'],
            'full_name' => $u['full_name'],
            'email' => $u['email'],
            'status' => $u['status'],
            'has_password' => (bool) $u['has_password'],
            'has_pin' => (bool) $u['has_pin'],
            'last_login_at' => $u['last_login_at'],
            'roles' => $byUser[(int) $u['id']] ?? [],
        ], $users);
    }

    /**
     * Gebruikers die zich op een toestel van deze vestiging mogen aanmelden (tegels).
     *
     * @return list<array{id: int, display_name: string}>
     */
    public function tilesForLocation(int $organizationId, int $locationId, string $permission): array
    {
        $rows = $this->db->query(
            "SELECT DISTINCT u.id, u.display_name
               FROM POS_users u
               JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id AND ulr.location_id = ?
               JOIN POS_role_permissions rp ON rp.role_id = ulr.role_id AND rp.permission = ?
              WHERE u.organization_id = ? AND u.status = 'active' AND u.pin_hash IS NOT NULL
              ORDER BY u.display_name, u.id",
            [$locationId, $permission, $organizationId],
        )->fetchAll();

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'display_name' => (string) $r['display_name']], $rows);
    }

    public function create(int $organizationId, string $displayName, ?string $fullName, ?string $email, ?string $passwordHash, ?string $pinHash): int
    {
        $now = SystemClock::toDb($this->clock->now());
        $this->db->query(
            'INSERT INTO POS_users (organization_id, display_name, full_name, email, password_hash, password_changed_at, pin_hash, pin_changed_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$organizationId, $displayName, $fullName, $email, $passwordHash, $passwordHash !== null ? $now : null, $pinHash, $pinHash !== null ? $now : null],
        );

        return (int) $this->db->pdo()->lastInsertId();
    }

    public function updateProfile(int $organizationId, int $id, string $displayName, ?string $fullName, ?string $email): void
    {
        $this->db->query(
            'UPDATE POS_users SET display_name = ?, full_name = ?, email = ? WHERE organization_id = ? AND id = ?',
            [$displayName, $fullName, $email, $organizationId, $id],
        );
    }

    /** Zet een nieuw wachtwoord en maakt alle bestaande sessies ongeldig. */
    public function setPasswordHash(int $organizationId, int $id, ?string $hash, bool $invalidateSessions = true): void
    {
        $this->db->query(
            'UPDATE POS_users SET password_hash = ?, password_changed_at = ?, session_version = session_version + ? WHERE organization_id = ? AND id = ?',
            [$hash, SystemClock::toDb($this->clock->now()), $invalidateSessions ? 1 : 0, $organizationId, $id],
        );
    }

    public function setPinHash(int $organizationId, int $id, ?string $hash, bool $invalidateSessions = true): void
    {
        $this->db->query(
            'UPDATE POS_users SET pin_hash = ?, pin_changed_at = ?, session_version = session_version + ? WHERE organization_id = ? AND id = ?',
            [$hash, SystemClock::toDb($this->clock->now()), $invalidateSessions ? 1 : 0, $organizationId, $id],
        );
    }

    public function setStatus(int $organizationId, int $id, string $status): void
    {
        $now = SystemClock::toDb($this->clock->now());
        $this->db->query(
            'UPDATE POS_users SET status = ?, disabled_at = ?, session_version = session_version + 1 WHERE organization_id = ? AND id = ?',
            [$status, $status === 'active' ? null : $now, $organizationId, $id],
        );
    }

    /** GDPR: persoonsgegevens wissen, id behouden voor historiek. */
    public function anonymize(int $organizationId, int $id): void
    {
        $this->db->transaction(function () use ($organizationId, $id): void {
            $this->db->query('DELETE FROM POS_user_location_roles WHERE organization_id = ? AND user_id = ?', [$organizationId, $id]);
            $this->db->query(
                "UPDATE POS_users SET display_name = ?, full_name = NULL, email = NULL, password_hash = NULL, pin_hash = NULL,
                        status = 'anonymized', disabled_at = COALESCE(disabled_at, ?), session_version = session_version + 1
                  WHERE organization_id = ? AND id = ?",
                ['Ex-medewerker #' . $id, SystemClock::toDb($this->clock->now()), $organizationId, $id],
            );
        });
    }

    public function recordLogin(int $organizationId, int $id): void
    {
        $this->db->query('UPDATE POS_users SET last_login_at = ? WHERE organization_id = ? AND id = ?', [SystemClock::toDb($this->clock->now()), $organizationId, $id]);
    }

    public function sessionVersion(int $organizationId, int $id): int
    {
        return (int) $this->db->query('SELECT session_version FROM POS_users WHERE organization_id = ? AND id = ?', [$organizationId, $id])->fetchColumn();
    }
}
