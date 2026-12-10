<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Audit\AuditLogger;
use App\Modules\Devices\DeviceRepository;
use App\Services\Security\RateLimiter;
use App\Services\Security\TokenGenerator;

/**
 * Toestel-identiteit: koppelen met een eenmalige code en herkennen via een token-cookie.
 */
final class DeviceAuth
{
    public const COOKIE = 'horecapos_device';
    /** Chrome begrenst cookies op 400 dagen. */
    private const COOKIE_DAYS = 400;
    private const PAIR_MAX = 10;
    private const PAIR_WINDOW = 900;
    private const PAIR_LOCK = 900;

    /** @var array<string, mixed>|null|false false = nog niet opgezocht */
    private array|null|false $resolved = false;

    public function __construct(
        private DeviceRepository $devices,
        private TokenGenerator $tokens,
        private RateLimiter $limiter,
        private AuditLogger $audit,
        private Config $config,
    ) {
    }

    /** @return array<string, mixed>|null actief toestel van dit verzoek */
    public function current(Request $request): ?array
    {
        if ($this->resolved !== false) {
            return $this->resolved;
        }
        $token = $request->cookie(self::COOKIE);
        if ($token === null || !preg_match('/^[A-Za-z0-9_-]{43}$/', $token)) {
            return $this->resolved = null;
        }
        $device = $this->devices->findActiveByTokenHash(TokenGenerator::hash($token));
        if ($device === null) {
            return $this->resolved = null;
        }
        foreach (['id', 'organization_id', 'location_id', 'staff_auto_lock_seconds'] as $key) {
            $device[$key] = (int) $device[$key];
        }
        $this->devices->touch($device['id'], $device['last_seen_at']);
        $this->reportPending($request, $device);

        return $this->resolved = $device;
    }

    /**
     * Sprint 21B: de kassa vermeldt bij elke aanvraag hoeveel offline handelingen nog wachten,
     * als "aantal" of "aantal;unix-seconden van de oudste". De dagafsluiting waarschuwt daarmee.
     *
     * @param array<string, mixed> $device
     */
    private function reportPending(Request $request, array $device): void
    {
        $header = $request->header('X-Offline-Pending');
        if ($header === null || !preg_match('/^(\d{1,6})(?:;(\d{9,11}))?$/', trim($header), $m)) {
            return;
        }
        $pending = (int) $m[1];
        $since = null;
        if ($pending > 0 && isset($m[2])) {
            $ts = min((int) $m[2], time());
            $since = gmdate('Y-m-d H:i:s', $ts);
        }
        $stored = (int) ($device['offline_pending'] ?? 0);
        $storedSince = isset($device['offline_pending_since']) ? substr((string) $device['offline_pending_since'], 0, 19) : null;
        if ($pending === $stored && ($pending === 0 || $since === null || $since === $storedSince)) {
            return;
        }
        $this->devices->reportPending((int) $device['id'], $pending, $since ?? $storedSince ?? gmdate('Y-m-d H:i:s'));
    }

    /**
     * Koppelt dit toestel met een koppelcode en zet de token-cookie op de response.
     *
     * @return array<string, mixed> het gekoppelde toestel
     */
    public function pair(Request $request, string $code, Response $response): array
    {
        $ip = $request->ip((bool) $this->config->get('app.trust_proxy', false));
        $key = 'pair:ip:' . $ip;
        $locked = $this->limiter->lockedFor($key);
        if ($locked > 0) {
            throw HttpException::tooManyAttempts($locked);
        }

        $normalized = TokenGenerator::normalizePairingCode($code);
        $device = strlen($normalized) === 8 ? $this->devices->findPendingByPairingHash(TokenGenerator::hash($normalized)) : null;
        $token = $this->tokens->token();
        if ($device === null || !$this->devices->activate((int) $device['id'], TokenGenerator::hash($token))) {
            $this->limiter->hit($key, self::PAIR_MAX, self::PAIR_WINDOW, self::PAIR_LOCK);
            throw new HttpException(422, 'invalid_pairing_code', 'Ongeldige of verlopen koppelcode.');
        }

        $this->audit->record((int) $device['organization_id'], 'device.paired', (int) $device['location_id'], null, (int) $device['id'], 'device', (int) $device['id'], ['type' => $device['type']]);

        $response->setCookie(self::COOKIE, $token, [
            'expires' => time() + self::COOKIE_DAYS * 86400,
            'path' => '/',
            'secure' => $this->secureCookies($request),
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
        $this->resolved = false;

        return $device;
    }

    public function secureCookies(Request $request): bool
    {
        return (bool) $this->config->get('session.secure', true)
            && $request->isSecure((bool) $this->config->get('app.trust_proxy', false));
    }
}
