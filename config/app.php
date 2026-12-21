<?php

declare(strict_types=1);

use App\Core\Env;
use App\Middleware\SecurityHeadersMiddleware;

return [
    'name' => Env::get('APP_NAME', 'HorecaPOS'),

    // production | staging | local | testing
    'env' => Env::get('APP_ENV', 'production'),

    // Toont technische foutdetails. Wordt in productie altijd geforceerd op false.
    'debug' => Env::bool('APP_DEBUG', false),

    'url' => Env::get('APP_URL', ''),

    // Geheime sleutel (pepper voor PIN's). Genereer met: php scripts/generate-key.php
    // Alleen in .env op de server; nooit in Git of in de database.
    'key' => Env::get('APP_KEY', ''),

    // Indien de applicatie in een submap draait (bv. /kassa), anders leeg laten.
    'base_path' => Env::get('APP_BASE_PATH', ''),

    // Weergavetijdzone. De database bewaart tijden in UTC.
    'timezone' => Env::get('APP_TIMEZONE', 'Europe/Brussels'),
    'locale' => Env::get('APP_LOCALE', 'nl_BE'),

    // Alleen true zetten als de hosting een reverse proxy gebruikt die X-Forwarded-Proto correct zet.
    'trust_proxy' => Env::bool('APP_TRUST_PROXY', false),

    // Optioneel: kommagescheiden IP's of CIDR-blokken van de reverse proxy (bv. het Docker-netwerk
    // van Nginx Proxy Manager). Ingevuld = doorgestuurde headers alleen aanvaarden van die adressen.
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) Env::get('APP_TRUSTED_PROXIES', ''))))),

    // Middleware die op elk verzoek draait.
    'middleware' => [
        SecurityHeadersMiddleware::class,
        \App\Middleware\MaintenanceMiddleware::class,
    ],

    // Sprint 11: onderhoudsmodus (bv. tijdens een verhuis): alles 503 behalve /api/health.
    'maintenance' => Env::bool('MAINTENANCE_MODE', false),

    // Sprint 20: extra ontvanger van de bewakingsmails (naast de platformbeheerders); leeg = alleen zij.
    'monitor_email' => Env::get('MONITOR_EMAIL', ''),
];
