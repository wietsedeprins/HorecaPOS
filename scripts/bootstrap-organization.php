#!/usr/bin/env php
<?php

/**
 * Maakt SQL voor de eerste organisatie, vestiging, standaardrollen en eigenaar.
 * Er wordt niets in een database geschreven: voer de uitvoer uit in phpMyAdmin.
 *
 *   php scripts/bootstrap-organization.php > bootstrap.sql
 *
 * Het wachtwoord wordt verborgen gevraagd en lokaal gehasht; het verlaat je computer nooit.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Console\Prompt;
use App\Modules\Organization\OrganizationBootstrapSql;
use App\Services\Security\PasswordHasher;
use App\Modules\Users\UserService;

Prompt::info('HorecaPOS - eerste organisatie en eigenaar (uitvoer = SQL voor phpMyAdmin)');
$organization = Prompt::ask('Handelsnaam van de zaak');
$location = Prompt::ask('Naam van de vestiging', $organization);
$name = Prompt::ask('Naam van de eigenaar op de kassategel (bv. "Wietse")');
$email = mb_strtolower(Prompt::ask('E-mailadres van de eigenaar (login back-office)'));
$password = Prompt::secret('Wachtwoord (min. ' . UserService::MIN_PASSWORD_LENGTH . ' tekens)');
$repeat = Prompt::secret('Herhaal wachtwoord');

$errors = [];
foreach (['Handelsnaam' => [$organization, 150], 'Vestiging' => [$location, 150], 'Naam' => [$name, 50]] as $label => [$value, $max]) {
    if ($value === '' || mb_strlen($value) > $max) {
        $errors[] = "$label: verplicht, maximaal $max tekens.";
    }
}
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    $errors[] = 'Ongeldig e-mailadres.';
}
if (($problem = App\Services\Security\PasswordPolicy::problem($password)) !== null) {
    $errors[] = 'Wachtwoord: ' . $problem;
}
if (!hash_equals($password, $repeat)) {
    $errors[] = 'Wachtwoorden verschillen.';
}
if ($errors !== []) {
    Prompt::info('FOUT: ' . implode(' ', $errors));
    exit(1);
}

try {
    echo OrganizationBootstrapSql::build($organization, $location, $name, $email, (new PasswordHasher())->hash($password));
} catch (InvalidArgumentException $e) {
    Prompt::info('FOUT: ' . $e->getMessage());
    exit(1);
}
Prompt::info('Klaar. Voer de SQL uit in phpMyAdmin en verwijder daarna het bestand.');
Prompt::info('Meld je daarna aan op /beheer en stel je kassa-PIN in.');
