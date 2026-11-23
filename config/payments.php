<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // Basisadres van de SumUp-API. Alleen in een testomgeving aanpassen (bv. een nep-server);
    // buiten testing/local moet het https zijn.
    'sumup_base_url' => Env::get('SUMUP_BASE_URL', 'https://api.sumup.com'),

    // Hoe lang de kassa op de terminal wacht voor ze "verlopen" toont (H4).
    'wait_seconds' => 180,
];
