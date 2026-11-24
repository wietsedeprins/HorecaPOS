<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\ValidationException;
use App\Core\Logging\Logger;
use App\Modules\Users\UserService;
use App\Services\Security\PasswordHasher;
use App\Services\Security\RateLimiter;

/**
 * Eerste platformbeheerder aanmaken via de browser (/platform/setup), voor wie geen PHP op de
 * eigen computer heeft (alternatief voor scripts/platform-user.php). Zelfde beveiliging als /setup:
 *
 *  1. alleen als PLATFORM_SETUP_TOKEN in .env staat (min. 32 tekens), door de uitbater zelf gezet;
 *  2. alleen zolang er NOG GEEN platformbeheerder bestaat: daarna definitief uit, ook met token;
 *  3. fout token: 5 pogingen per 15 minuten, daarna 1 uur blokkade; elke poging gelogd;
 *  4. een databaseslot: twee gelijktijdige pogingen kunnen nooit allebei slagen.
 * Geen standaardwachtwoord; de tweestapsverificatie wordt bij de eerste aanmelding verplicht ingesteld.
 */
final class PlatformSetupService
{
    private const MIN_TOKEN_LENGTH = 32;
    private const LOCK_NAME = 'horecapos_platform_setup';

    public function __construct(
        private Database $db,
        private Config $config,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        private Logger $logger,
        private PlatformAudit $audit,
    ) {
    }

    public function isAvailable(): bool
    {
        if (strlen((string) $this->config->get('setup.platform_token', '')) < self::MIN_TOKEN_LENGTH) {
            return false;
        }
        try {
            return (int) $this->db->query('SELECT COUNT(*) FROM POS_platform_users')->fetchColumn() === 0;
        } catch (\Throwable) {
            return false; // bv. migratie van Sprint 10 nog niet uitgevoerd
        }
    }

    /** @param array{setup_token: string, display_name: string, email: string, password: string} $data */
    public function run(Request $request, array $data): int
    {
        if (!$this->isAvailable()) {
            throw HttpException::notFound();
        }
        $ip = $request->ip((bool) $this->config->get('app.trust_proxy', false));
        $key = 'platform-setup:ip:' . $ip;
        $locked = $this->limiter->lockedFor($key);
        if ($locked > 0) {
            throw HttpException::tooManyAttempts($locked);
        }
        if (!hash_equals((string) $this->config->get('setup.platform_token'), $data['setup_token'])) {
            $this->limiter->hit($key, 5, 900, 3600);
            $this->logger->warning('Platform-setup: ongeldig token');
            $this->audit->record(null, null, 'platform.setup_failed');
            throw ValidationException::field('setup_token', 'Ongeldig token.');
        }
        if (mb_strlen($data['password']) < UserService::MIN_PASSWORD_LENGTH) {
            throw ValidationException::field('password', 'Minimaal ' . UserService::MIN_PASSWORD_LENGTH . ' tekens.');
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $stmt->execute([self::LOCK_NAME]);
        if ((int) $stmt->fetchColumn() !== 1) {
            throw HttpException::conflict('setup_busy', 'Er loopt al een poging. Probeer opnieuw.');
        }
        try {
            if (!$this->isAvailable()) {
                throw HttpException::notFound();
            }
            $this->db->query('INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES (?, ?, ?)',
                [mb_strtolower(trim($data['email'])), trim($data['display_name']), $this->hasher->hash($data['password'])]);
            $id = (int) $pdo->lastInsertId();
            $this->audit->record($id, null, 'platform.setup');
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::LOCK_NAME]);
        }
        $this->limiter->clear($key);
        $this->logger->notice('Platform-setup voltooid: eerste platformbeheerder aangemaakt', ['platform_user_id' => $id]);

        return $id;
    }
}
