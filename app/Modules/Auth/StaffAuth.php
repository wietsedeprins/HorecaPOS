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
    /**
     * Sprint 18 (B3): blokkade na 5 foute PIN's, langer bij elke volgende blokkade binnen 24 uur:
     * 5 minuten, 30 minuten, daarna 4 uur. Vanaf de derde krijgt de eigenaar een e-mail.
     */
    public const PIN_LOCK_STEPS = [300, 1800, 14400];
    public const PIN_MAIL_FROM_LOCK = 3;
    /**
     * Sprint 21B: wie op dit toestel met PIN aanmeldde, kan daarna nog 24 uur zonder internet
     * wisselen (niet eigenaars en managers). Het toestel controleert de PIN dan zelf.
     */
    public const OFFLINE_HOURS = 24;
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
        private ?\App\Core\Database\Database $db = null,
        private ?\App\Services\Mail\MailQueue $mail = null,
        private ?\App\Services\Security\AppKey $appKey = null,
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

    /**
     * Naam-tegels. Sprint 21B: `offline_tag` verandert als de PIN, de sessieversie of de rechten
     * wijzigen; de kassa wist dan haar offline-gegevens voor die medewerker. Null = mag niet
     * offline aanmelden (eigenaar, manager, keukenscherm).
     *
     * @return list<array{id: int, display_name: string, offline_tag: ?string}>
     */
    public function tiles(array $device): array
    {
        $permission = self::requiredPermission((string) $device['type']);
        if ($permission === null) {
            return [];
        }

        return array_map(fn (array $u): array => [
            'id' => $u['id'],
            'display_name' => $u['display_name'],
            'offline_tag' => $this->offlineAllowed($device, $u['id']) ? $this->offlineTag($device, $u) : null,
        ], $this->users->tilesForLocation($device['organization_id'], $device['location_id'], $permission));
    }

    /** Sprint 21B: mag deze medewerker op dit toestel later zonder internet aanmelden? */
    public function offlineAllowed(array $device, int $userId): bool
    {
        return in_array($device['type'], ['pos', 'tablet', 'handheld'], true) && $this->appKey !== null
            && !$this->isElevated((int) $device['organization_id'], $userId);
    }

    /**
     * Kenmerk van PIN + sessieversie + geldigheid (HMAC met een eigen sleutel, 16 tekens): zegt
     * niets over de PIN, maar verandert als die verandert.
     *
     * @param array<string, mixed> $user
     */
    public function offlineTag(array $device, array $user): string
    {
        $key = $this->appKey?->derive('offline-pin-tag-v1') ?? '';

        return substr(hash_hmac('sha256', implode('|', [$device['id'], $user['id'], $user['pin_hash'], $user['session_version'], $user['valid_until'] ?? '']), $key), 0, 16);
    }

    /**
     * Sprint 21B: tot wanneer deze medewerker na deze aanmelding offline mag wisselen (ISO 8601,
     * UTC), of null. Nooit later dan de einddatum van een vrijwilliger.
     *
     * @param array<string, mixed> $user
     */
    private function offlineUntil(array $device, array $user): ?string
    {
        if (!$this->offlineAllowed($device, (int) $user['id'])) {
            return null;
        }
        $until = $this->clock->now()->modify('+' . self::OFFLINE_HOURS . ' hours');
        if (!empty($user['valid_until'])) {
            $valid = new \DateTimeImmutable((string) $user['valid_until'], new \DateTimeZone('UTC'));
            if ($valid < $until) {
                $until = $valid;
            }
        }

        return $until->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /** @return array{id: int, display_name: string, permissions: list<string>} */
    public function login(array $device, int $userId, string $pin, ?string $newPin = null): array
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
            $earlier = $this->recentLocks($orgId, $userId);
            $lock = self::PIN_LOCK_STEPS[min($earlier, count(self::PIN_LOCK_STEPS) - 1)];
            $nowLocked = $this->limiter->hit($key, self::PIN_MAX, self::PIN_WINDOW, $lock);
            $this->audit->record($orgId, $nowLocked ? 'auth.pin.locked' : 'auth.pin.failed', $device['location_id'], null, $device['id'], 'user', $user !== null ? $userId : null,
                $nowLocked ? ['lock_seconds' => $lock, 'lock_number' => $earlier + 1] : []);
            if ($nowLocked && $user !== null && $earlier + 1 >= self::PIN_MAIL_FROM_LOCK) {
                $this->mailOwners($device, $user, $earlier + 1, $lock);
            }
            throw new HttpException(401, 'invalid_credentials', 'Onjuiste PIN.');
        }

        $this->limiter->clear($key);

        // Sprint 18 (B3): eigenaars en managers hebben een PIN van 6 cijfers. Een kortere PIN werkt
        // nog één keer: om hem te vervangen (in dezelfde aanvraag, met new_pin).
        $elevated = $this->isElevated($orgId, $userId);
        if ($elevated && strlen($pin) < PinHasher::ELEVATED_LENGTH || $newPin !== null) {
            if ($newPin === null) {
                throw HttpException::conflict('pin_change_required', 'Kies een nieuwe PIN van 6 cijfers: eigenaars en managers gebruiken voortaan een langere PIN.');
            }
            PinHasher::assertAcceptableFor($newPin, $elevated, 'new_pin');
            if (hash_equals($pin, $newPin)) {
                throw \App\Core\Http\ValidationException::field('new_pin', 'Kies een andere PIN dan de huidige.');
            }
            $this->users->setPinHash($orgId, $userId, $this->pins->hash($newPin), false);
            $this->audit->record($orgId, 'user.pin.changed', $device['location_id'], $userId, $device['id'], 'user', $userId);
        } elseif ($this->pins->needsRehash((string) $user['pin_hash'])) {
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

        $fresh = $this->users->find($orgId, $userId) ?? $user; // PIN kan net vervangen zijn
        $offlineUntil = $this->offlineUntil($device, $fresh);

        return [
            'id' => $userId, 'display_name' => (string) $user['display_name'], 'permissions' => $permissions,
            'offline_until' => $offlineUntil,
            'offline_tag' => $offlineUntil !== null ? $this->offlineTag($device, $fresh) : null,
        ];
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

    /** Eigenaar of manager in minstens één vestiging. */
    public function isElevated(int $orgId, int $userId): bool
    {
        foreach ($this->access->locationsForUser($orgId, $userId) as $location) {
            if (in_array($location['role_code'], PinHasher::ELEVATED_ROLES, true)) {
                return true;
            }
        }

        return false;
    }

    /** Aantal PIN-blokkades van deze medewerker in de laatste 24 uur (sinds de laatste opheffing). */
    public function recentLocks(int $orgId, int $userId): int
    {
        if ($this->db === null) {
            return 0;
        }
        $since = \App\Core\Clock\SystemClock::toDb($this->clock->now()->modify('-1 day'));
        $unlocked = $this->db->query(
            "SELECT MAX(occurred_at) FROM POS_audit_log WHERE subject_type = 'user' AND subject_id = ? AND organization_id = ? AND action = 'auth.pin.unlocked' AND occurred_at >= ?",
            [$userId, $orgId, $since],
        )->fetchColumn();

        return (int) $this->db->query(
            "SELECT COUNT(*) FROM POS_audit_log WHERE subject_type = 'user' AND subject_id = ? AND organization_id = ? AND action = 'auth.pin.locked' AND occurred_at >= ?",
            [$userId, $orgId, is_string($unlocked) && $unlocked > $since ? $unlocked : $since],
        )->fetchColumn();
    }

    /**
     * Sprint 18 (B3): blokkade opheffen (Beheer → Personeel) op alle toestellen van de organisatie.
     * De teller voor de langere blokkades begint opnieuw.
     */
    public function unlock(int $orgId, int $userId, int $actorUserId): void
    {
        if ($this->db !== null) {
            foreach ($this->db->query('SELECT id FROM POS_devices WHERE organization_id = ?', [$orgId])->fetchAll(\PDO::FETCH_COLUMN) as $deviceId) {
                $this->limiter->clear('pin:' . (int) $deviceId . ':' . $userId);
            }
        }
        $this->audit->record($orgId, 'auth.pin.unlocked', null, $actorUserId, null, 'user', $userId);
    }

    /** Is deze medewerker nu op een toestel geblokkeerd? @return int resterende seconden (hoogste) */
    public function lockedSeconds(int $orgId, int $userId): int
    {
        $max = 0;
        if ($this->db !== null) {
            foreach ($this->db->query('SELECT id FROM POS_devices WHERE organization_id = ?', [$orgId])->fetchAll(\PDO::FETCH_COLUMN) as $deviceId) {
                $max = max($max, $this->limiter->lockedFor('pin:' . (int) $deviceId . ':' . $userId));
            }
        }

        return $max;
    }

    /** @param array<string, mixed> $device @param array<string, mixed> $user */
    private function mailOwners(array $device, array $user, int $number, int $lockSeconds): void
    {
        if ($this->db === null || $this->mail === null) {
            return;
        }
        $orgId = (int) $device['organization_id'];
        $emails = $this->db->query(
            "SELECT DISTINCT u.email FROM POS_users u
               JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id
               JOIN POS_roles r ON r.organization_id = ulr.organization_id AND r.id = ulr.role_id AND r.code = 'owner'
              WHERE u.organization_id = ? AND u.status = 'active' AND u.email IS NOT NULL",
            [$orgId],
        )->fetchAll(\PDO::FETCH_COLUMN);
        $hours = $lockSeconds >= 3600 ? intdiv($lockSeconds, 3600) . ' uur' : intdiv($lockSeconds, 60) . ' minuten';
        $body = "Hallo,\n\nOp het toestel \"" . $device['name'] . "\" werd vandaag voor de {$number}e keer vijf keer een foute PIN ingegeven voor "
            . $user['display_name'] . ". Die medewerker kan daar nu $hours niet aanmelden.\n\n"
            . "Was dat de medewerker zelf (PIN vergeten)? Stel dan een nieuwe PIN in via Beheer → Personeel; daar kun je de blokkade ook opheffen.\n"
            . "Was het niemand van jullie? Dan probeert iemand een PIN te raden. Kijk wie aan het toestel kan, en stel voor de zekerheid een nieuwe PIN in.\n\n"
            . "Dit is een automatisch bericht van HorecaPOS.\n";
        foreach ($emails as $email) {
            $this->mail->enqueue($orgId, (string) $email, 'HorecaPOS: herhaaldelijk een foute PIN', $body);
        }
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
