<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Clock\ClockInterface;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\ValidationException;
use App\Modules\Access\AccessRepository;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Modules\Users\UserRepository;
use App\Services\Security\AppKey;
use App\Services\Security\Base32;
use App\Services\Security\RateLimiter;
use App\Services\Security\SecretBox;
use App\Services\Security\Totp;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Tweestapsverificatie (TOTP) voor de back-office: instellen, controleren, herstelcodes, reset.
 */
final class MfaService
{
    public const ISSUER = 'HorecaPOS';
    public const RECOVERY_CODES = 10;
    private const SECRET_PURPOSE = 'mfa-secret-v1';
    private const RECOVERY_PURPOSE = 'mfa-recovery-v1';
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    private const MAX_ATTEMPTS = 5;
    private const WINDOW = 900;
    private const LOCK = 900;

    public function __construct(
        private Database $db,
        private MfaRepository $mfa,
        private UserRepository $users,
        private AccessRepository $access,
        private SecretBox $box,
        private AppKey $appKey,
        private RateLimiter $limiter,
        private AuditLogger $audit,
        private Authorizer $authz,
        private ClockInterface $clock,
    ) {
    }

    public function isConfirmed(int $organizationId, int $userId): bool
    {
        return ($this->mfa->find($organizationId, $userId)['confirmed_at'] ?? null) !== null;
    }

    public function recoveryCodesLeft(int $organizationId, int $userId): int
    {
        return $this->mfa->recoveryCodesLeft($organizationId, $userId);
    }

    /**
     * Nieuw (onbevestigd) geheim + QR-code. Vervangt een eerdere, niet-bevestigde poging.
     *
     * @return array{secret: string, uri: string, qr: string}
     */
    public function startEnrollment(int $organizationId, int $userId, string $account): array
    {
        if ($this->isConfirmed($organizationId, $userId)) {
            throw HttpException::conflict('mfa_already_enabled', 'Tweestapsverificatie is al ingesteld.');
        }
        $secret = Totp::generateSecret();
        $this->mfa->saveUnconfirmed($organizationId, $userId, $this->box->encrypt($secret, self::SECRET_PURPOSE));
        $uri = Totp::uri($secret, $account, self::ISSUER);
        $qr = (new QRCode(new QROptions(['outputBase64' => true, 'eccLevel' => \chillerlan\QRCode\Common\EccLevel::M])))->render($uri);

        return ['secret' => trim(chunk_split(Base32::encode($secret), 4, ' ')), 'uri' => $uri, 'qr' => $qr];
    }

    /**
     * Bevestigt de instelling met een eerste code en geeft de herstelcodes (eenmalig zichtbaar).
     *
     * @return list<string>
     */
    public function confirmEnrollment(int $organizationId, int $userId, string $code): array
    {
        $row = $this->mfa->find($organizationId, $userId);
        if ($row === null || $row['confirmed_at'] !== null) {
            throw HttpException::conflict('mfa_not_pending', 'Start eerst het instellen van tweestapsverificatie.');
        }
        $this->guardThrottle($userId);
        $step = Totp::verify($this->box->decrypt($row['secret_encrypted'], self::SECRET_PURPOSE), $code, $this->now(), null);
        if ($step === null) {
            $this->fail($organizationId, $userId);
        }
        return $this->db->transaction(function () use ($organizationId, $userId, $step): array {
            $this->mfa->confirm($organizationId, $userId, $step);
            $codes = $this->newRecoveryCodes($organizationId, $userId);
            $this->limiter->clear($this->throttleKey($userId));
            $this->audit->record($organizationId, 'mfa.enabled', null, $userId, null, 'user', $userId);

            return $codes;
        });
    }

    /** Controleert een TOTP-code of herstelcode bij het aanmelden. Gooit een fout bij een ongeldige code. */
    public function verify(int $organizationId, int $userId, string $code): void
    {
        $row = $this->mfa->find($organizationId, $userId);
        if ($row === null || $row['confirmed_at'] === null) {
            throw HttpException::conflict('mfa_not_enabled', 'Tweestapsverificatie is niet ingesteld.');
        }
        $this->guardThrottle($userId);
        $clean = strtoupper((string) preg_replace('/[\s-]/', '', $code));

        if (preg_match('/^\d{6}$/', $clean)) {
            $step = Totp::verify($this->box->decrypt($row['secret_encrypted'], self::SECRET_PURPOSE), $clean, $this->now(), $row['last_used_step']);
            if ($step !== null && $this->mfa->useStep($organizationId, $userId, $step)) {
                $this->limiter->clear($this->throttleKey($userId));
                return;
            }
        } elseif (strlen($clean) === 10 && $this->mfa->useRecoveryCode($organizationId, $userId, $this->recoveryHash($clean))) {
            $this->limiter->clear($this->throttleKey($userId));
            $this->audit->record($organizationId, 'mfa.recovery_code.used', null, $userId, null, 'user', $userId, [
                'left' => $this->mfa->recoveryCodesLeft($organizationId, $userId),
            ]);
            return;
        }
        $this->fail($organizationId, $userId);
    }

    /** @return list<string> nieuwe herstelcodes (de oude vervallen) */
    public function regenerateRecoveryCodes(AuthContext $ctx, string $code): array
    {
        $this->verify($ctx->organizationId, $ctx->userId, $code);
        $codes = $this->newRecoveryCodes($ctx->organizationId, $ctx->userId);
        $this->audit->record($ctx->organizationId, 'mfa.recovery_codes.regenerated', null, $ctx->userId, null, 'user', $ctx->userId);

        return $codes;
    }

    /** Eigenaar zet MFA van iemand anders terug (bv. telefoon kwijt). Alle sessies van die persoon vervallen. */
    public function reset(AuthContext $ctx, int $targetUserId): void
    {
        $this->authz->require($ctx, Permission::ORGANIZATION_MANAGE);
        if ($targetUserId === $ctx->userId) {
            throw HttpException::conflict('self_action', 'Je eigen tweestapsverificatie reset je met het resetscript (zie documentatie).');
        }
        $target = $this->users->find($ctx->organizationId, $targetUserId);
        if ($target === null) {
            throw HttpException::notFound();
        }
        $targetPermissions = array_map(static fn (array $l): array => $l['permissions'], $this->access->locationsForUser($ctx->organizationId, $targetUserId));
        $this->authz->requireCanManageUser($ctx, $targetUserId, $targetPermissions);

        $this->db->transaction(function () use ($ctx, $targetUserId): void {
            $this->mfa->delete($ctx->organizationId, $targetUserId);
            $this->db->query('UPDATE POS_users SET session_version = session_version + 1 WHERE organization_id = ? AND id = ?', [$ctx->organizationId, $targetUserId]);
            $this->audit->record($ctx->organizationId, 'mfa.reset', null, $ctx->userId, null, 'user', $targetUserId);
        });
    }

    public function recoveryHash(string $code): string
    {
        return hash_hmac('sha256', strtoupper((string) preg_replace('/[\s-]/', '', $code)), $this->appKey->derive(self::RECOVERY_PURPOSE));
    }

    /** @return list<string> */
    private function newRecoveryCodes(int $organizationId, int $userId): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $code = '';
            for ($j = 0; $j < 10; $j++) {
                $code .= self::RECOVERY_ALPHABET[random_int(0, strlen(self::RECOVERY_ALPHABET) - 1)];
            }
            $codes[] = substr($code, 0, 5) . '-' . substr($code, 5);
        }
        $this->mfa->replaceRecoveryCodes($organizationId, $userId, array_map([$this, 'recoveryHash'], $codes));

        return $codes;
    }

    private function guardThrottle(int $userId): void
    {
        $locked = $this->limiter->lockedFor($this->throttleKey($userId));
        if ($locked > 0) {
            throw HttpException::tooManyAttempts($locked);
        }
    }

    private function fail(int $organizationId, int $userId): never
    {
        $locked = $this->limiter->hit($this->throttleKey($userId), self::MAX_ATTEMPTS, self::WINDOW, self::LOCK);
        $this->audit->record($organizationId, $locked ? 'mfa.locked' : 'mfa.failed', null, $userId, null, 'user', $userId);
        throw ValidationException::field('code', 'Ongeldige of al gebruikte code.');
    }

    private function throttleKey(int $userId): string
    {
        return 'mfa:user:' . $userId;
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
