<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\Request;
use App\Core\Http\ValidationException;
use App\Modules\Audit\AuditLogger;
use App\Modules\Auth\EmailTokens;
use App\Modules\Users\UserRepository;
use App\Modules\Users\UserService;
use App\Services\Mail\MailQueue;
use App\Services\Security\PasswordHasher;
use App\Services\Security\RateLimiter;
use App\Services\Security\SecretBox;

/**
 * Zelf aanmelden (Sprint 10, N3). Staat uit tot de marktintroductie (SIGNUP_ENABLED). Eerst een
 * bevestigingsmail met een link (24 uur, eenmalig); pas daarna bestaat de organisatie. Het antwoord
 * verraadt niet of een e-mailadres al bestaat. De gegevens in de link staan versleuteld in de database.
 */
final class SignupService
{
    public const TTL = 86400;
    private const PURPOSE = 'signup.payload';

    public function __construct(
        private Database $db,
        private Config $config,
        private EmailTokens $tokens,
        private MailQueue $mail,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        private SecretBox $secrets,
        private UserRepository $users,
        private OrganizationProvisioner $provisioner,
        private AuditLogger $audit,
    ) {
    }

    public function enabled(): bool
    {
        return (bool) $this->config->get('saas.signup_enabled', false);
    }

    /** @param array<string, mixed> $data */
    public function start(Request $request, array $data): void
    {
        $this->requireEnabled();
        $in = new Input($data);
        $org = trim((string) $in->string('organization_name', true, 150, 2));
        $name = trim((string) $in->string('display_name', true, 100, 2));
        $email = mb_strtolower((string) $in->email('email', true));
        $password = (string) $in->secret('password', true, 200);
        $in->validate();
        if (($data['accept_terms'] ?? false) !== true) {
            throw ValidationException::field('accept_terms', 'Ga akkoord met de voorwaarden en de privacyverklaring.');
        }
        if (mb_strlen($password) < UserService::MIN_PASSWORD_LENGTH) {
            throw ValidationException::field('password', 'Minimaal ' . UserService::MIN_PASSWORD_LENGTH . ' tekens.');
        }
        $ip = $request->ip((bool) $this->config->get('app.trust_proxy', false));
        if ($this->limiter->hit('signup:ip:' . $ip, 5, 3600, 3600)) {
            throw HttpException::tooManyAttempts(3600);
        }
        // Valstrik voor bots: een verborgen veld dat mensen leeg laten. Zelfde antwoord, niets versturen.
        if (trim((string) ($data['website'] ?? '')) !== '' || $this->limiter->hit('signup:email:' . $email, 3, 3600, 3600)) {
            return;
        }
        if ($this->users->findByEmail($email) !== null) {
            $this->mail->enqueue(null, $email, 'HorecaPOS: je hebt al een account',
                "Hallo,\n\nIemand probeerde met dit e-mailadres een nieuwe vereniging aan te melden bij HorecaPOS. Je hebt al een account.\n\n"
                . "Wachtwoord vergeten? Gebruik \"Wachtwoord vergeten\" op " . $this->tokens->link('/beheer') . "\n\nWas jij dit niet? Dan hoef je niets te doen.\n");

            return;
        }
        $payload = base64_encode($this->secrets->encrypt((string) json_encode([
            'organization_name' => $org, 'display_name' => $name, 'password_hash' => $this->hasher->hash($password),
            'sample_catalog' => ($data['sample_catalog'] ?? false) === true,
        ], JSON_UNESCAPED_UNICODE), self::PURPOSE));
        $token = $this->tokens->create('signup', $email, null, $payload, self::TTL);
        $this->mail->enqueue(null, $email, 'HorecaPOS: bevestig je aanmelding',
            "Hallo $name,\n\nBevestig binnen 24 uur de aanmelding van \"$org\" bij HorecaPOS via deze link:\n\n"
            . $this->tokens->link('/aanmelden?bevestig=' . $token) . "\n\n"
            . 'Daarna kun je je aanmelden en start je proefperiode van ' . (int) $this->config->get('saas.trial_days', 15) . " dagen.\n\n"
            . "Vroeg je dit niet aan? Negeer dan deze e-mail.\n");
    }

    /** @return array{organization: string, email: string} */
    public function confirm(string $token): array
    {
        $this->requireEnabled();
        $row = $this->tokens->consume('signup', $token);
        if ($row === null) {
            throw new HttpException(410, 'link_expired', 'Deze link is verlopen of al gebruikt. Meld je opnieuw aan.');
        }
        $email = (string) $row['email'];
        $p = json_decode($this->secrets->decrypt((string) base64_decode((string) $row['payload'], true), self::PURPOSE), true);
        if (!is_array($p) || $this->users->findByEmail($email) !== null) {
            throw new HttpException(409, 'already_registered', 'Met dit e-mailadres bestaat al een account. Meld je aan of gebruik "Wachtwoord vergeten".');
        }
        $ids = $this->provisioner->provision((string) $p['organization_name'], (string) $p['organization_name'], (string) $p['display_name'], $email,
            (string) $p['password_hash'], 'signup', (int) $this->config->get('saas.trial_days', 15));
        if (!empty($p['sample_catalog'])) {
            $this->sampleCatalog($ids['organization_id']);
        }
        $this->audit->record($ids['organization_id'], 'organization.signed_up', $ids['location_id'], $ids['owner_id'], null, 'user', $ids['owner_id']);
        // Sprint 11 (P6): welkomstmail met de eerste stappen.
        $days = (int) $this->config->get('saas.trial_days', 15);
        $this->mail->enqueue($ids['organization_id'], $email, 'Welkom bij HorecaPOS',
            'Hallo ' . $p['display_name'] . ",\n\n\"" . $p['organization_name'] . "\" staat klaar. Je proefperiode van $days dagen is gestart.\n\n"
            . "Zo begin je:\n"
            . '1. Meld je aan in Beheer en stel de tweestapsverificatie in: ' . $this->tokens->link('/beheer') . "\n"
            . "2. Volg het tabblad Start: catalogus, tafels, personeel met een PIN.\n"
            . "3. Koppel je gsm of tablet aan de toog (Beheer → Toestellen) en doe een proefbestelling.\n\n"
            . 'Hulp nodig? ' . $this->tokens->link('/help/eerste-stappen') . "\n\nVeel succes!\n");

        return ['organization' => (string) $p['organization_name'], 'email' => $email];
    }

    /** Kleine voorbeeldcatalogus voor een vereniging (niet btw-plichtig: alles op D), aan te passen. */
    private function sampleCatalog(int $org): void
    {
        $bar = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Bar'", [$org])->fetchColumn();
        $items = [
            'Dranken' => [['Pils', 200, 2], ['Cola', 200, 2], ['Water', 150, 2], ['Koffie', 200, 2]],
            'Snacks' => [['Chips', 150, null], ['Croque', 400, null]],
            'Kaarten' => [['Drankkaart 20 vakjes', 2000, null]],
        ];
        $sort = 0;
        foreach ($items as $category => $products) {
            $this->db->query('INSERT INTO POS_categories (organization_id, name, sort_order) VALUES (?, ?, ?)', [$org, $category, ++$sort]);
            $cat = (int) $this->db->pdo()->lastInsertId();
            foreach ($products as [$name, $price, $tokens]) {
                $this->db->query("INSERT INTO POS_products (organization_id, category_id, production_area_id, name, tax_label_eat_in, tax_label_take_away, is_token_card) VALUES (?, ?, ?, ?, 'D', 'D', ?)",
                    [$org, $cat, $category === 'Kaarten' ? null : $bar, $name, (int) ($category === 'Kaarten')]);
                $this->db->query('INSERT INTO POS_product_variants (organization_id, product_id, price_cents, token_count) VALUES (?, ?, ?, ?)', [$org, (int) $this->db->pdo()->lastInsertId(), $price, $tokens]);
            }
        }
    }

    private function requireEnabled(): void
    {
        if (!$this->enabled()) {
            throw HttpException::notFound();
        }
    }
}
