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

    // Limieten uit het goedgekeurde voorstel (§ 4.9).
    private const EMAIL_MAX = 5;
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
    ) {
    }

    public function login(Request $request, string $email, string $password): AuthContext
    {
        $email = mb_strtolower(trim($email));
        $ip = $request->ip((bool) $this->config->get('app.trust_proxy', false));
        $emailKey = 'login:email:' . $email;
        $ipKey = 'login:ip:' . $ip;

        $locked = max($this->limiter->lockedFor($emailKey), $this->limiter->lockedFor($ipKey));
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
        $this->users->recordLogin($orgId, $userId);

        $this->session->regenerate();
        $this->session->put(self::SESSION_USER, $userId);
        $this->session->put(self::SESSION_ORG, $orgId);
        $this->session->put(self::SESSION_VERSION, (int) $user['session_version']);
        $this->audit->record($orgId, 'auth.login.succeeded', null, $userId, null, 'user', $userId);

        $this->resolved = $ctx;
        $this->resolvedOnce = true;

        return $ctx;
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
        if (!is_int($userId) || !is_int($orgId)) {
            return null;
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
        $this->session->forget(self::SESSION_USER);
        $this->session->forget(self::SESSION_ORG);
        $this->session->forget(self::SESSION_VERSION);
        $this->session->regenerate();
        $this->resolved = null;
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
