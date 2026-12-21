<?php

declare(strict_types=1);

use App\Core\Env;

/*
 * Sprint 10: e-mail (wachtwoord vergeten, aanmelden, abonnement). Geen wachtwoorden in Git:
 * alleen in .env op de server.
 *   MAIL_DRIVER=mail  → PHP mail() van de hosting (one.com)
 *   MAIL_DRIVER=smtp  → SMTP van een maildienst (bv. Brevo of Mailjet), poort 587 (STARTTLS) of 465 (SSL)
 *   MAIL_DRIVER=log   → niets versturen, alleen loggen (lokaal en in tests)
 */
return [
    'driver' => Env::get('MAIL_DRIVER', 'mail'),
    'from_address' => Env::get('MAIL_FROM_ADDRESS', ''),
    'from_name' => Env::get('MAIL_FROM_NAME', 'HorecaPOS'),
    'smtp_host' => Env::get('MAIL_SMTP_HOST', ''),
    'smtp_port' => (int) Env::get('MAIL_SMTP_PORT', '587'),
    'smtp_username' => Env::get('MAIL_SMTP_USERNAME', ''),
    'smtp_password' => Env::get('MAIL_SMTP_PASSWORD', ''),
    // Testomgeving: kommagescheiden adressen of domeinen (bv. "beheer@voorbeeld.be,@omewiet.be")
    // die echt mail krijgen. Andere berichten komen in storage/logs/mail.log. Bij APP_ENV=staging
    // geldt de lijst altijd (leeg = niets versturen).
    'allowlist' => array_values(array_filter(array_map('trim', explode(',', (string) Env::get('MAIL_ALLOWLIST', ''))))),
];
