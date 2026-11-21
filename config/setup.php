<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // Eenmalig installatietoken (min. 32 tekens). Alleen invullen voor de eerste installatie;
    // na het aanmaken van de eerste zaak is /setup definitief uitgeschakeld. Daarna verwijderen.
    'token' => (string) Env::get('SETUP_TOKEN', ''),
];
