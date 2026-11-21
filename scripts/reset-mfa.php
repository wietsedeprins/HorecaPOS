#!/usr/bin/env php
<?php

/**
 * Maakt SQL om de tweestapsverificatie van een gebruiker te wissen (bv. de eigenaar die telefoon
 * én herstelcodes kwijt is). Andere gebruikers reset een eigenaar gewoon in /beheer.
 *
 *   php scripts/reset-mfa.php > reset-mfa.sql
 *
 * Zonder lokale PHP: vraag Claude om dit bestand voor je e-mailadres te maken (bevat geen geheimen).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Core\Console\Prompt;
use App\Modules\Organization\OrganizationBootstrapSql;

$email = mb_strtolower(Prompt::ask('E-mailadres'));
if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    Prompt::info('FOUT: ongeldig e-mailadres.');
    exit(1);
}
echo OrganizationBootstrapSql::resetMfa($email);
Prompt::info('Klaar. Voer de SQL uit in phpMyAdmin; de controle moet mfa = 0 tonen.');
