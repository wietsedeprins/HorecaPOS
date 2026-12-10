<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Logging\Logger;
use App\Core\Session\SessionManager;
use App\Modules\Access\AccessRepository;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Users\UserRepository;
use App\Services\Security\PasswordHasher;
use App\Services\Security\RateLimiter;

/**
 * Aanmelden in de back-office met e-mail + wachtwoord.
 */
final class BackofficeAuth
{
    public const SESSION_USER = 'auth.user_id';
    public const SESSION_ORG = 'auth.organization_id';
    public const SESSION_VERSION = 'auth.session_version';
    public const SESSION_MFA = 'auth.mfa_verified_at';
    public const SESSION_PENDING = 'auth.pending';
    /** Een half aangemelde sessie (wachtwoord ok, code nog niet) blijft 5 minuten geldig. */
    private const PENDING_TTL = 300;

    public const STATE_AUTHENTICATED = 'authenticated';
    public const STATE_MFA_REQUIRED = 'mfa_required';
    public const STATE_ENROLLMENT_REQUIRED = 'mfa_enrollment_required';

    // Limieten uit het goedgekeurde voorstel (§ 4.9).
    // Sprint 18 (B4): 5 fouten per e-mailadres én IP-adres blokkeren alleen dat IP-adres voor dat
    // account. Zo kan iemand van buiten de eigenaar niet meer buitensluiten door fout te raden. Per
    // e-mailadres (alle IP-adressen samen) blijft een ruimere grens: 50 per uur, dan 1 uur dicht.
    private const EMAIL_MAX = 5;
    private const EMAIL_TOTAL_MAX = 50;
    private const EMAIL_TOTAL_WINDOW = 3600;
    private const EMAIL_TOTAL_LOCK = 3600;
    private const IP_MAX = 30;
    private const WINDOW = 900;
    private const LOCK = 900;

    private ?AuthContext $resolved = null;
    private bool $resolvedOnce = false;

    public function __construct(
        private UserRepository $users,
        private AccessRepository $access,
        private OrganizationRepository $organizations,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        private AuditLogger $audit,
        private SessionManager $session,
        private Logger $logger,
        private Config $config,
        private MfaService $mfa,
        private \App\Core\Clock\ClockInterface $clock,
    ) {
    }

    /**
     * Stap 1: e-mail + wachtwoord. Geeft nooit meteen een volledige sessie: tweestapsverificatie
     * is verplicht voor iedereen met back-office-toegang (beslissing D10).
     *
     * @return array{state: string, context: AuthContext}
     */
    public function login(Request $request, string $email, string $password): array
    {
        $email = mb_strtolower(trim($email));
        $ip = $request->ip((bool) $this->config->get('app.trust_proxy', false));
        $emailKey = 'login:email-ip:' . $email . '|' . $ip;
        $totalKey = 'login:email:' . $email;
        $ipKey = 'login:ip:' . $ip;

        $locked = max($this->limiter->lockedFor($emailKey), $this->limiter->lockedFor($totalKey), $this->limiter->lockedFor($ipKey));
        if ($locked > 0) {
            throw HttpException::tooManyAttempts($locked);
        }
        $this->limiter->prune();

        $user = $this->users->findByEmail($email);
        $valid = false;
        if ($user !== null && $user['status'] === 'active' && $user['password_hash'] !== null) {
            $valid = $this->hasher->verify($password, (string) $user['password_hash']);
        } else {
            $this->hasher->verifyDummy($password); // gelijke responstijd
        }
        if ($valid && !$this->organizations->isActive((int) $user['organization_id'])) {
            $valid = false;
        }

        if (!$valid) {
            $emailLocked = $this->limiter->hit($emailKey, self::EMAIL_MAX, self::WINDOW, self::LOCK);
            $emailLocked = $this->limiter->hit($totalKey, self::EMAIL_TOTAL_MAX, self::EMAIL_TOTAL_WINDOW, self::EMAIL_TOTAL_LOCK) || $emailLocked;
            $this->limiter->hit($ipKey, self::IP_MAX, self::WINDOW, self::LOCK);
            if ($user !== null) {
                $this->audit->record((int) $user['organization_id'], $emailLocked ? 'auth.login.locked' : 'auth.login.failed', null, null, null, 'user', (int) $user['id']);
            } else {
                $this->logger->notice('Back-office-login mislukt voor onbekend account');
            }
            throw new HttpException(401, 'invalid_credentials', 'E-mailadres of wachtwoord is onjuist.');
        }

        $orgId = (int) $user['organization_id'];
        $userId = (int) $user['id'];
        $ctx = $this->buildContext($user);
        if (!$ctx->can(Permission::BACKOFFICE_ACCESS)) {
            $this->audit->record($orgId, 'auth.login.denied', null, $userId, null, 'user', $userId);
            throw HttpException::forbidden('Je account heeft geen toegang tot de back-office.');
        }

        $this->limiter->clear($emailKey);
        if ($this->hasher->needsRehash((string) $user['password_hash'])) {
            $this->users->setPasswordHash($orgId, $userId, $this->hasher->hash($password), false);
        }
        $confirmed = $this->mfa->isConfirmed($orgId, $userId);
        $this->session->regenerate();
        $this->clearFullSession();
        $this->session->put(self::SESSION_PENDING, [
            'user_id' => $userId,
            'organization_id' => $orgId,
            'session_version' => (int) $user['session_version'],
            'purpose' => $confirmed ? 'verify' : 'enroll',
            'expires_at' => $this->clock->now()->getTimestamp() + self::PENDING_TTL,
        ]);
        $this->audit->record($orgId, 'auth.password.succeeded', null, $userId, null, 'user', $userId);

        return ['state' => $confirmed ? self::STATE_MFA_REQUIRED : self::STATE_ENROLLMENT_REQUIRED, 'context' => $ctx];
    }

    /**
     * Half aangemelde sessie (na wachtwoord, vóór code), of null.
     *
     * @return array{user_id: int, organization_id: int, session_version: int, purpose: string, expires_at: int, email: string}|null
     */
    public function pending(): ?array
    {
        $p = $this->session->get(self::SESSION_PENDING);
        if (!is_array($p) || (int) ($p['expires_at'] ?? 0) < $this->clock->now()->getTimestamp()) {
            return null;
        }
        $user = $this->users->find((int) $p['organization_id'], (int) $p['user_id']);
        if ($user === null || $user['status'] !== 'active' || (int) $user['session_version'] !== (int) $p['session_version']
            || !$this->organizations->isActive((int) $p['organization_id'])) {
            return null;
        }
        $p['email'] = (string) $user['email'];

        return $p;
    }

    /** Stap 2a: code (of herstelcode) controleren en volledig aanmelden. */
    public function completeMfa(string $code): AuthContext
    {
        $p = $this->requirePending('verify');
        $this->mfa->verify($p['organization_id'], $p['user_id'], $code);

        return $this->promote($p);
    }

    /** @return array{secret: string, uri: string, qr: string} */
    public function startEnrollment(): array
    {
        $p = $this->requirePending('enroll');

        return $this->mfa->startEnrollment($p['organization_id'], $p['user_id'], $p['email']);
    }

    /**
     * Stap 2b: eerste code bevestigt de instelling; daarna volledig aangemeld.
     *
     * @return array{context: AuthContext, recovery_codes: list<string>}
     */
    public function confirmEnrollment(string $code): array
    {
        $p = $this->requirePending('enroll');
        $codes = $this->mfa->confirmEnrollment($p['organization_id'], $p['user_id'], $code);

        return ['context' => $this->promote($p), 'recovery_codes' => $codes];
    }

    /** @return array<string, mixed> */
    private function requirePending(string $purpose): array
    {
        $p = $this->pending();
        if ($p === null) {
            throw new HttpException(401, 'mfa_session_expired', 'Meld je opnieuw aan met je wachtwoord.');
        }
        if ($p['purpose'] !== $purpose) {
            throw HttpException::conflict('mfa_wrong_step', $purpose === 'enroll' ? 'Tweestapsverificatie is al ingesteld; geef je code in.' : 'Stel eerst tweestapsverificatie in.');
        }

        return $p;
    }

    /** @param array<string, mixed> $p */
    private function promote(array $p): AuthContext
    {
        $orgId = (int) $p['organization_id'];
        $userId = (int) $p['user_id'];
        $this->session->regenerate();
        $this->session->forget(self::SESSION_PENDING);
        $this->session->put(self::SESSION_USER, $userId);
        $this->session->put(self::SESSION_ORG, $orgId);
        $this->session->put(self::SESSION_VERSION, (int) $p['session_version']);
        $this->session->put(self::SESSION_MFA, $this->clock->now()->getTimestamp());
        $this->users->recordLogin($orgId, $userId);
        $this->audit->record($orgId, 'auth.login.succeeded', null, $userId, null, 'user', $userId);
        $this->resolvedOnce = false;

        $ctx = $this->current();
        if ($ctx === null) {
            throw HttpException::unauthorized();
        }

        return $ctx;
    }

    private function clearFullSession(): void
    {
        foreach ([self::SESSION_USER, self::SESSION_ORG, self::SESSION_VERSION, self::SESSION_MFA] as $key) {
            $this->session->forget($key);
        }
        $this->resolved = null;
        $this->resolvedOnce = false;
    }

    /** Aangemelde back-office-gebruiker, of null. Controleert status en session_version per request. */
    public function current(): ?AuthContext
    {
        if ($this->resolvedOnce) {
            return $this->resolved;
        }
        $this->resolvedOnce = true;

        $userId = $this->session->get(self::SESSION_USER);
        $orgId = $this->session->get(self::SESSION_ORG);
        if (!is_int($userId) || !is_int($orgId) || !is_int($this->session->get(self::SESSION_MFA))) {
            return null; // ook sessies van vóór de MFA-update (zonder MFA-vlag) zijn ongeldig
        }
        $user = $this->users->find($orgId, $userId);
        if ($user === null
            || $user['status'] !== 'active'
            || $user['password_hash'] === null
            || (int) $user['session_version'] !== (int) $this->session->get(self::SESSION_VERSION, -1)
            || !$this->organizations->isActive($orgId)) {
            return null;
        }

        return $this->resolved = $this->buildContext($user);
    }

    public function logout(): void
    {
        $ctx = $this->current();
        if ($ctx !== null) {
            $this->audit->record($ctx->organizationId, 'auth.logout', null, $ctx->userId, null, 'user', $ctx->userId);
        }
        $this->clearFullSession();
        $this->session->forget(self::SESSION_PENDING);
        $this->session->regenerate();
    }

    /** Na een eigen wachtwoord-/PIN-wijziging: huidige sessie geldig houden. */
    public function refreshSessionVersion(int $organizationId, int $userId): void
    {
        if ($this->session->get(self::SESSION_USER) === $userId) {
            $this->session->put(self::SESSION_VERSION, $this->users->sessionVersion($organizationId, $userId));
        }
    }

    /** @param array<string, mixed> $user */
    private function buildContext(array $user): AuthContext
    {
        return new AuthContext(
            (int) $user['id'],
            (int) $user['organization_id'],
            (string) $user['display_name'],
            $user['email'] !== null ? (string) $user['email'] : null,
            $this->access->locationsForUser((int) $user['organization_id'], (int) $user['id']),
        );
    }
}
