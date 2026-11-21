<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Clock\ClockInterface;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Session\SessionManager;
use App\Modules\Access\AccessRepository;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Users\UserRepository;
use App\Services\Security\PinHasher;
use App\Services\Security\RateLimiter;

/**
 * Personeel op een gekoppeld toestel: naam-tegel + PIN (beslissing B1), automatische
 * vergrendeling na inactiviteit (B9).
 */
final class StaffAuth
{
    public const SESSION_KEY = 'staff';
    private const PIN_MAX = 5;
    private const PIN_WINDOW = 300;
    private const PIN_LOCK = 300;
    /** Laatste activiteit hooguit om de 5 seconden wegschrijven. */
    private const TOUCH_INTERVAL = 5;

    public function __construct(
        private UserRepository $users,
        private AccessRepository $access,
        private PinHasher $pins,
        private RateLimiter $limiter,
        private AuditLogger $audit,
        private SessionManager $session,
        private ClockInterface $clock,
    ) {
    }

    /** Recht dat nodig is om op dit type toestel aan te melden; null = geen personeel. */
    public static function requiredPermission(string $deviceType): ?string
    {
        return match ($deviceType) {
            'pos', 'tablet', 'handheld' => Permission::POS_ACCESS,
            'kds' => Permission::KDS_ACCESS,
            default => null,
        };
    }

    /** @return list<array{id: int, display_name: string}> */
    public function tiles(array $device): array
    {
        $permission = self::requiredPermission((string) $device['type']);

        return $permission === null ? [] : $this->users->tilesForLocation($device['organization_id'], $device['location_id'], $permission);
    }

    /** @return array{id: int, display_name: string, permissions: list<string>} */
    public function login(array $device, int $userId, string $pin): array
    {
        $key = 'pin:' . $device['id'] . ':' . $userId;
        $locked = $this->limiter->lockedFor($key);
        if ($locked > 0) {
            throw HttpException::tooManyAttempts($locked);
        }

        $orgId = $device['organization_id'];
        $permission = self::requiredPermission((string) $device['type']);
        $user = $this->users->find($orgId, $userId);
        $permissions = $user !== null ? ($this->access->locationsForUser($orgId, $userId)[$device['location_id']]['permissions'] ?? []) : [];
        $eligible = $permission !== null && $user !== null && $user['status'] === 'active' && $user['pin_hash'] !== null
            && in_array($permission, $permissions, true);

        $valid = false;
        if ($eligible) {
            $valid = $this->pins->verify($pin, (string) $user['pin_hash']);
        } else {
            $this->pins->verifyDummy($pin);
        }

        if (!$valid) {
            $nowLocked = $this->limiter->hit($key, self::PIN_MAX, self::PIN_WINDOW, self::PIN_LOCK);
            $this->audit->record($orgId, $nowLocked ? 'auth.pin.locked' : 'auth.pin.failed', $device['location_id'], null, $device['id'], 'user', $user !== null ? $userId : null);
            throw new HttpException(401, 'invalid_credentials', 'Onjuiste PIN.');
        }

        $this->limiter->clear($key);
        if ($this->pins->needsRehash((string) $user['pin_hash'])) {
            $this->users->setPinHash($orgId, $userId, $this->pins->hash($pin), false);
        }

        $this->session->regenerate();
        $this->session->put(self::SESSION_KEY, [
            'device_id' => $device['id'],
            'user_id' => $userId,
            'session_version' => (int) $user['session_version'],
            'last_activity' => $this->clock->now()->getTimestamp(),
        ]);
        $this->audit->record($orgId, 'auth.pin.succeeded', $device['location_id'], $userId, $device['id'], 'user', $userId);

        return ['id' => $userId, 'display_name' => (string) $user['display_name'], 'permissions' => $permissions];
    }

    /**
     * Aangemelde medewerker op dit toestel, of null (niet aangemeld, vergrendeld of ongeldig).
     * Werkt de laatste activiteit bij.
     *
     * @return array{id: int, display_name: string, permissions: list<string>}|null
     */
    public function current(Request $request, array $device): ?array
    {
        $staff = $this->session->get(self::SESSION_KEY);
        if (!is_array($staff) || ($staff['device_id'] ?? null) !== $device['id']) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();
        // Keukenschermen hangen vast in de keuken: geen automatische vergrendeling (wel sessie-time-outs).
        if ($device['type'] !== 'kds' && $now - (int) $staff['last_activity'] > $device['staff_auto_lock_seconds']) {
            return null; // automatisch vergrendeld
        }
        $user = $this->users->find($device['organization_id'], (int) $staff['user_id']);
        if ($user === null || $user['status'] !== 'active' || (int) $user['session_version'] !== (int) $staff['session_version']) {
            return null;
        }
        $permissions = $this->access->locationsForUser($device['organization_id'], (int) $user['id'])[$device['location_id']]['permissions'] ?? [];
        $required = self::requiredPermission((string) $device['type']);
        if ($required === null || !in_array($required, $permissions, true)) {
            return null;
        }

        if ($now - (int) $staff['last_activity'] >= self::TOUCH_INTERVAL) {
            $wasWritable = $this->session->isWritable();
            if (!$wasWritable) {
                $this->session->start($request, true);
            }
            $staff['last_activity'] = $now;
            $this->session->put(self::SESSION_KEY, $staff);
            if (!$wasWritable) {
                $this->session->close();
            }
        }

        return ['id' => (int) $user['id'], 'display_name' => (string) $user['display_name'], 'permissions' => $permissions];
    }

    public function lock(array $device): void
    {
        $staff = $this->session->get(self::SESSION_KEY);
        if (is_array($staff) && ($staff['device_id'] ?? null) === $device['id']) {
            $this->audit->record($device['organization_id'], 'auth.staff.locked', $device['location_id'], (int) $staff['user_id'], $device['id'], 'user', (int) $staff['user_id']);
        }
        $this->session->forget(self::SESSION_KEY);
        $this->session->regenerate();
    }
}
