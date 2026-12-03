#!/usr/bin/env php
<?php

/**
 * Maakt SQL om het wachtwoord van een gebruiker opnieuw in te stellen (bv. een eigenaar die
 * het wachtwoord vergeten is). Er is geen SSH en (nog) geen herstel per e-mail.
 *
 *   php scripts/reset-password.php > reset.sql
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Console\Prompt;
use App\Modules\Organization\OrganizationBootstrapSql;
use App\Modules\Users\UserService;
use App\Services\Security\PasswordHasher;

$email = mb_strtolower(Prompt::ask('E-mailadres'));
$password = Prompt::secret('Nieuw wachtwoord (min. ' . UserService::MIN_PASSWORD_LENGTH . ' tekens)');
$repeat = Prompt::secret('Herhaal wachtwoord');

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || App\Services\Security\PasswordPolicy::problem($password) !== null || !hash_equals($password, $repeat)) {
    Prompt::info('FOUT: ongeldig e-mailadres, wachtwoord te kort of te vaak gebruikt of wachtwoorden verschillen.');
    exit(1);
}

echo OrganizationBootstrapSql::resetPassword($email, (new PasswordHasher())->hash($password));
Prompt::info('Klaar. Voer de SQL uit in phpMyAdmin; de controle-SELECT moet 1 rij tonen.');
