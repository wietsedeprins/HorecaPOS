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

    // Indien de applicatie in een submap draait (bv. /kassa), anders leeg laten.
    'base_path' => Env::get('APP_BASE_PATH', ''),

    // Weergavetijdzone. De database bewaart tijden in UTC.
    'timezone' => Env::get('APP_TIMEZONE', 'Europe/Brussels'),
    'locale' => Env::get('APP_LOCALE', 'nl_BE'),

    // Alleen true zetten als de hosting een reverse proxy gebruikt die X-Forwarded-Proto correct zet.
    'trust_proxy' => Env::bool('APP_TRUST_PROXY', false),

    // Middleware die op elk verzoek draait.
    'middleware' => [
        SecurityHeadersMiddleware::class,
    ],
];
