#!/usr/bin/env php
<?php

/**
 * Maakt SQL om een platformbeheerder aan te maken (Sprint 10). Er is bewust geen pagina die dat doet:
 * je voert de SQL zelf uit in phpMyAdmin. Het wachtwoord staat er alleen als hash in. Bij de eerste
 * aanmelding op /platform stel je de tweestapsverificatie in (verplicht).
 *
 *   php scripts/platform-user.php > platform-user.sql
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Console\Prompt;
use App\Modules\Users\UserService;
use App\Services\Security\PasswordHasher;

$email = mb_strtolower(trim(Prompt::ask('E-mailadres van de platformbeheerder')));
$name = trim(Prompt::ask('Naam'));
$password = Prompt::secret('Wachtwoord (min. ' . UserService::MIN_PASSWORD_LENGTH . ' tekens)');
$repeat = Prompt::secret('Herhaal wachtwoord');

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || $name === '' || App\Services\Security\PasswordPolicy::problem($password) !== null || !hash_equals($password, $repeat)) {
    Prompt::info('FOUT: ongeldig e-mailadres, geen naam, wachtwoord te kort of te vaak gebruikt of wachtwoorden verschillen.');
    exit(1);
}

$q = static fn (string $v): string => "'" . str_replace(['\\', "'"], ['\\\\', "''"], $v) . "'";
echo "-- HorecaPOS: platformbeheerder aanmaken. Bevat geen wachtwoord, alleen een hash. Verwijder dit bestand na gebruik.\n";
echo "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;\n";
echo 'INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES (' . $q($email) . ', ' . $q($name) . ', ' . $q((new PasswordHasher())->hash($password)) . ");\n";
echo 'SELECT id, email, display_name FROM POS_platform_users WHERE email = ' . $q($email) . ";\n";
Prompt::info('Klaar. Voer de SQL uit in phpMyAdmin en meld je aan op /platform (tweestapsverificatie instellen).');
