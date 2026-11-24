<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // Eenmalig installatietoken (min. 32 tekens). Alleen invullen voor de eerste installatie;
    // na het aanmaken van de eerste zaak is /setup definitief uitgeschakeld. Daarna verwijderen.
    'token' => (string) Env::get('SETUP_TOKEN', ''),

    // Sprint 12b: eenmalig token (min. 32 tekens) om via /platform/setup de EERSTE platformbeheerder
    // aan te maken, zonder PHP op je computer. Werkt alleen zolang er geen platformbeheerder is.
    // Daarna verwijderen uit .env.
    'platform_token' => (string) Env::get('PLATFORM_SETUP_TOKEN', ''),
];
