<?php

declare(strict_types=1);

use App\Core\Env;

/*
 * Sprint 10: HorecaPOS als dienst. Zolang HorecaPOS op one.com staat, blijft zelf aanmelden uit en
 * draait Mollie in testmodus (test_-sleutel). De Mollie-sleutel voor abonnementen is die van de
 * uitbater van het platform; ze staat alleen in .env, nooit in Git of in de chat.
 */
return [
    'signup_enabled' => Env::bool('SIGNUP_ENABLED', false),
    // Sprint 11: startpagina en help vindbaar voor zoekmachines (pas bij de marktintroductie).
    'site_public' => Env::bool('SITE_PUBLIC', false),
    'trial_days' => (int) Env::get('SAAS_TRIAL_DAYS', '15'),
    'price_cents' => (int) Env::get('SAAS_PRICE_CENTS', '2000'),
    'grace_days' => 14,
    'retention_days' => 90,
    'mollie_api_key' => Env::get('MOLLIE_PLATFORM_API_KEY', ''),
    // Sprint 17: toeslag per extra vestiging per maand (incl. btw) en het maximum aantal vestigingen.
    'location_price_cents' => (int) Env::get('SAAS_LOCATION_PRICE_CENTS', '1000'),
    'max_locations' => (int) Env::get('MAX_LOCATIONS', '10'),
    // Sprint 16: hardware kopen (B) en huren (C) vanuit Beheer. Aanraden (A) en aanvragen via de
    // website staan altijd aan. Pas aanzetten als er pakketten, voorraad en Mollie (live) klaar zijn.
    'hardware_sales' => Env::bool('HARDWARE_SALES_ENABLED', false),
    'hardware_rental' => Env::bool('HARDWARE_RENTAL_ENABLED', false),
    // Sprint 15: getuigenis op de startpagina, alleen als ze ingevuld is (echt en met toestemming).
    'testimonial' => [
        'quote' => (string) Env::get('SITE_TESTIMONIAL_QUOTE', ''),
        'name' => (string) Env::get('SITE_TESTIMONIAL_NAME', ''),
        'org' => (string) Env::get('SITE_TESTIMONIAL_ORG', ''),
    ],
];
