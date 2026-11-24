<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Session\SessionManager;
use App\Services\Security\Base32;
use App\Services\Security\PasswordHasher;
use App\Services\Security\RateLimiter;
use App\Services\Security\SecretBox;
use App\Services\Security\Totp;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Aanmelden in platformbeheer (Sprint 10, N8): aparte accounts (POS_platform_users), los van de
 * verenigingen. Tweestapsverificatie is altijd verplicht; de sessie vervalt na 30 minuten zonder
 * activiteit en bij elke wijziging van het account (session_version).
 */
final class PlatformAuth
{
    private const KEY_PENDING = 'platform.pending';
    private const KEY_USER = 'platform.user_id';
    private const KEY_VERSION = 'platform.session_version';
    private const KEY_SEEN = 'platform.last_seen';
    private const IDLE = 1800;
    private const PENDING_TTL = 300;
    private const MFA_PURPOSE = 'platform.mfa';

    public function __construct(
        private Database $db,
        private SessionManager $session,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        private ClockInterface $clock,
        private SecretBox $box,
        private Config $config,
        private PlatformAudit $audit,
    ) {
    }

    /** @return string volgende stap: mfa_enroll of mfa */
    public function login(Request $request, string $email, string $password): string
    {
        $email = mb_strtolower(trim($email));
        $ip = $request->ip((bool) $this->config->get('app.trust_proxy', false));
        $keys = ['platform:email:' . $email, 'platform:ip:' . $ip];
        $locked = max($this->limiter->lockedFor($keys[0]), $this->limiter->lockedFor($keys[1]));
        if ($locked > 0) {
            throw HttpException::tooManyAttempts($locked);
        }
        $u = $this->db->query('SELECT * FROM POS_platform_users WHERE email = ?', [$email])->fetch();
        $ok = false;
        if ($u !== false && $u['status'] === 'active') {
            $ok = $this->hasher->verify($password, (string) $u['password_hash']);
        } else {
            $this->hasher->verifyDummy($password); // gelijke responstijd
        }
        if (!$ok || $u === false) {
            $this->limiter->hit($keys[0], 5, 900, 900);
            $this->limiter->hit($keys[1], 20, 900, 900);
            $this->audit->record(null, null, 'platform.login_failed', ['email' => $email]);
            throw new HttpException(401, 'invalid_credentials', 'Onjuist e-mailadres of wachtwoord.');
        }
        $this->limiter->clear($keys[0]);
        $this->session->regenerate();
        $this->session->put(self::KEY_PENDING, ['user_id' => (int) $u['id'], 'version' => (int) $u['session_version'], 'expires' => $this->clock->now()->getTimestamp() + self::PENDING_TTL]);

        return $u['mfa_confirmed_at'] === null ? 'mfa_enroll' : 'mfa';
    }

    /** @return array{secret: string, qr: string} */
    public function startEnrollment(): array
    {
        $u = $this->pendingUser();
        if ($u['mfa_confirmed_at'] !== null) {
            throw HttpException::conflict('mfa_already_enabled', 'Tweestapsverificatie is al ingesteld.');
        }
        $secret = Totp::generateSecret();
        $this->db->query('UPDATE POS_platform_users SET mfa_secret_encrypted = ? WHERE id = ?', [base64_encode($this->box->encrypt($secret, self::MFA_PURPOSE)), $u['id']]);
        $uri = Totp::uri($secret, (string) $u['email'], 'HorecaPOS Platform');

        return ['secret' => trim(chunk_split(Base32::encode($secret), 4, ' ')), 'qr' => (new QRCode(new QROptions(['outputBase64' => true])))->render($uri)];
    }

    /** Code controleren (instellen of aanmelden) en de sessie volledig maken. */
    public function verify(string $code): void
    {
        $u = $this->pendingUser();
        if ($u['mfa_secret_encrypted'] === null) {
            throw HttpException::conflict('mfa_not_started', 'Stel eerst de tweestapsverificatie in.');
        }
        if ($this->limiter->hit('platform:mfa:' . $u['id'], 5, 300, 900)) {
            throw HttpException::tooManyAttempts(900);
        }
        $secret = $this->box->decrypt((string) base64_decode((string) $u['mfa_secret_encrypted'], true), self::MFA_PURPOSE);
        $step = Totp::verify($secret, preg_replace('/\s+/', '', $code) ?? '', $this->clock->now()->getTimestamp(), $u['mfa_last_step'] !== null ? (int) $u['mfa_last_step'] : null);
        if ($step === null) {
            $this->audit->record((int) $u['id'], null, 'platform.mfa_failed');
            throw new HttpException(401, 'invalid_code', 'Onjuiste code.');
        }
        $this->limiter->clear('platform:mfa:' . $u['id']);
        $now = SystemClock::toDb($this->clock->now());
        $this->db->query('UPDATE POS_platform_users SET mfa_last_step = ?, mfa_confirmed_at = COALESCE(mfa_confirmed_at, ?), last_login_at = ? WHERE id = ?', [$step, $now, $now, $u['id']]);
        $this->session->regenerate();
        $this->session->forget(self::KEY_PENDING);
        $this->session->put(self::KEY_USER, (int) $u['id']);
        $this->session->put(self::KEY_VERSION, (int) $u['session_version']);
        $this->session->put(self::KEY_SEEN, $this->clock->now()->getTimestamp());
        $this->audit->record((int) $u['id'], null, 'platform.login');
    }

    /** @return array{id: int, email: string, display_name: string}|null */
    public function current(): ?array
    {
        $id = $this->session->get(self::KEY_USER);
        $seen = $this->session->get(self::KEY_SEEN);
        if (!is_int($id) || !is_int($seen) || $this->clock->now()->getTimestamp() - $seen > self::IDLE) {
            return null;
        }
        $u = $this->db->query('SELECT id, email, display_name, status, session_version FROM POS_platform_users WHERE id = ?', [$id])->fetch();
        if ($u === false || $u['status'] !== 'active' || (int) $u['session_version'] !== (int) $this->session->get(self::KEY_VERSION, -1)) {
            return null;
        }
        if ($this->session->isWritable()) {
            $this->session->put(self::KEY_SEEN, $this->clock->now()->getTimestamp());
        }

        return ['id' => (int) $u['id'], 'email' => (string) $u['email'], 'display_name' => (string) $u['display_name']];
    }

    public function logout(): void
    {
        foreach ([self::KEY_PENDING, self::KEY_USER, self::KEY_VERSION, self::KEY_SEEN] as $k) {
            $this->session->forget($k);
        }
        $this->session->regenerate();
    }

    /** @return array<string, mixed> */
    private function pendingUser(): array
    {
        $p = $this->session->get(self::KEY_PENDING);
        if (!is_array($p) || ($p['expires'] ?? 0) < $this->clock->now()->getTimestamp()) {
            throw new HttpException(401, 'mfa_session_expired', 'Meld je opnieuw aan met je wachtwoord.');
        }
        $u = $this->db->query('SELECT * FROM POS_platform_users WHERE id = ?', [(int) $p['user_id']])->fetch();
        if ($u === false || $u['status'] !== 'active' || (int) $u['session_version'] !== (int) $p['version']) {
            throw new HttpException(401, 'mfa_session_expired', 'Meld je opnieuw aan met je wachtwoord.');
        }

        return $u;
    }
}
