<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\ValidationException;
use App\Modules\Audit\AuditLogger;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Users\UserRepository;
use App\Modules\Users\UserService;
use App\Services\Mail\MailQueue;
use App\Services\Security\PasswordHasher;
use App\Services\Security\RateLimiter;

/**
 * Wachtwoord vergeten (Sprint 10). Het antwoord is altijd hetzelfde, of het e-mailadres nu bestaat
 * of niet. De link is 1 uur geldig en eenmalig; na het herstellen vervallen alle sessies. De
 * tweestapsverificatie blijft gewoon gevraagd bij het aanmelden.
 */
final class PasswordReset
{
    public const TTL = 3600;

    public function __construct(
        private UserRepository $users,
        private OrganizationRepository $organizations,
        private EmailTokens $tokens,
        private MailQueue $mail,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
        private AuditLogger $audit,
        private Config $config,
    ) {
    }

    public function request(Request $request, string $email): void
    {
        $email = mb_strtolower(trim($email));
        $ip = $request->ip((bool) $this->config->get('app.trust_proxy', false));
        if ($this->limiter->hit('reset:ip:' . $ip, 10, 3600, 3600)) {
            throw HttpException::tooManyAttempts(3600);
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || $this->limiter->hit('reset:email:' . $email, 3, 3600, 3600)) {
            return; // stil: geen verschil tonen
        }
        $user = $this->users->findByEmail($email);
        if ($user === null || $user['status'] !== 'active' || $user['password_hash'] === null || !$this->organizations->isActive((int) $user['organization_id'])) {
            return;
        }
        $token = $this->tokens->create('reset', $email, (int) $user['id'], null, self::TTL);
        $this->mail->enqueue((int) $user['organization_id'], $email, 'HorecaPOS: nieuw wachtwoord instellen',
            "Hallo " . $user['display_name'] . ",\n\n"
            . "Iemand (hopelijk jij) vroeg een nieuw wachtwoord voor HorecaPOS. Kies het binnen het uur via deze link:\n\n"
            . $this->tokens->link('/beheer?herstel=' . $token) . "\n\n"
            . "Vroeg je dit niet? Negeer dan deze e-mail; je wachtwoord blijft ongewijzigd.\n\n"
            . "Tweestapsverificatie blijft gewoon nodig bij het aanmelden.\n");
        $this->audit->record((int) $user['organization_id'], 'auth.password.reset_requested', null, null, null, 'user', (int) $user['id']);
    }

    public function reset(string $token, string $password): void
    {
        if (mb_strlen($password) < UserService::MIN_PASSWORD_LENGTH) {
            throw ValidationException::field('password', 'Minimaal ' . UserService::MIN_PASSWORD_LENGTH . ' tekens.');
        }
        $row = $this->tokens->consume('reset', $token);
        $user = $row !== null ? $this->users->findByEmail((string) $row['email']) : null;
        if ($user === null || (int) $user['id'] !== (int) $row['user_id'] || $user['status'] !== 'active') {
            throw new HttpException(410, 'link_expired', 'Deze link is verlopen of al gebruikt. Vraag een nieuwe aan.');
        }
        $this->users->setPasswordHash((int) $user['organization_id'], (int) $user['id'], $this->hasher->hash($password)); // alle sessies vervallen
        $this->limiter->clear('login:email:' . mb_strtolower((string) $user['email']));
        $this->audit->record((int) $user['organization_id'], 'auth.password.reset', null, (int) $user['id'], null, 'user', (int) $user['id']);
    }
}
