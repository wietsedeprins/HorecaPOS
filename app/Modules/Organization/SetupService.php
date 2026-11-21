<?php

declare(strict_types=1);

namespace App\Modules\Organization;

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
 * Eenmalige, beveiligde installatie van de eerste organisatie en eigenaar via de browser,
 * voor hosting zonder SSH en zonder lokale PHP.
 *
 * Beschikbaar ALLEEN als:
 *  1. SETUP_TOKEN in .env staat (min. 32 tekens) — de beheerder zet die zelf via SFTP;
 *  2. de database nog GEEN organisatie bevat.
 * Daarna is de functie definitief uitgeschakeld (ook als het token blijft staan).
 * Een fout token telt mee voor rate limiting (5 pogingen / 15 min, daarna 1 uur blokkade).
 */
final class SetupService
{
    private const MIN_TOKEN_LENGTH = 32;
    private const LOCK_NAME = 'horecapos_setup';

    public function __construct(
        private Database $db,
        private Config $config,
        private OrganizationProvisioner $provisioner,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        private Logger $logger,
    ) {
    }

    public function isAvailable(): bool
    {
        $token = (string) $this->config->get('setup.token', '');
        if (strlen($token) < self::MIN_TOKEN_LENGTH) {
            return false;
        }
        try {
            return (int) $this->db->query('SELECT COUNT(*) FROM POS_organizations')->fetchColumn() === 0;
        } catch (\Throwable) {
            return false; // bv. migraties nog niet uitgevoerd
        }
    }

    /**
     * @param array{setup_token: string, organization_name: string, location_name: string, display_name: string, email: string, password: string} $data
     * @return array{organization_id: int, location_id: int, owner_id: int}
     */
    public function run(Request $request, array $data): array
    {
        if (!$this->isAvailable()) {
            throw HttpException::notFound();
        }
        $key = 'setup:ip:' . $request->ip((bool) $this->config->get('app.trust_proxy', false));
        $locked = $this->limiter->lockedFor($key);
        if ($locked > 0) {
            throw HttpException::tooManyAttempts($locked);
        }
        if (!hash_equals((string) $this->config->get('setup.token'), $data['setup_token'])) {
            $this->limiter->hit($key, 5, 900, 3600);
            $this->logger->warning('Setup: ongeldig token');
            throw ValidationException::field('setup_token', 'Ongeldig installatietoken.');
        }
        if (mb_strlen($data['password']) < UserService::MIN_PASSWORD_LENGTH) {
            throw ValidationException::field('password', 'Minimaal ' . UserService::MIN_PASSWORD_LENGTH . ' tekens.');
        }

        // Serialiseren: twee gelijktijdige installaties mogen nooit allebei slagen.
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $stmt->execute([self::LOCK_NAME]);
        if ((int) $stmt->fetchColumn() !== 1) {
            throw HttpException::conflict('setup_busy', 'Er loopt al een installatie. Probeer opnieuw.');
        }
        try {
            if (!$this->isAvailable()) {
                throw HttpException::notFound();
            }
            $result = $this->provisioner->provision(
                $data['organization_name'],
                $data['location_name'],
                $data['display_name'],
                $data['email'],
                $this->hasher->hash($data['password']),
                'setup-page',
            );
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::LOCK_NAME]);
        }
        $this->limiter->clear($key);
        $this->logger->notice('Setup voltooid: eerste organisatie aangemaakt', ['organization_id' => $result['organization_id']]);

        return $result;
    }
}
