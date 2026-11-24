<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // Basisadres van de SumUp-API. Alleen in een testomgeving aanpassen (bv. een nep-server);
    // buiten testing/local moet het https zijn.
    'sumup_base_url' => Env::get('SUMUP_BASE_URL', 'https://api.sumup.com'),
    // Sprint 10: Mollie (betaalterminal en abonnementen). Alleen in local/testing een ander adres.
    'mollie_base_url' => Env::get('MOLLIE_BASE_URL', 'https://api.mollie.com/v2/'),

    // Hoe lang de kassa op de terminal wacht voor ze "verlopen" toont (H4).
    'wait_seconds' => 180,
];
