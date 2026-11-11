<?php

declare(strict_types=1);

use App\Core\Env;

return [
    'name' => Env::get('SESSION_NAME', 'horecapos_session'),
    // Secure-cookie wanneer het verzoek via HTTPS binnenkomt. Uitzetten enkel lokaal zonder HTTPS.
    'secure' => Env::bool('SESSION_SECURE', true),
    'same_site' => Env::get('SESSION_SAME_SITE', 'Lax'),
    'path' => Env::get('SESSION_PATH', '/'),
    // Map buiten de webroot (storage/ is afgeschermd). Leeg in .env = deze standaard.
    'save_path' => Env::get('SESSION_SAVE_PATH', '') ?: dirname(__DIR__) . '/storage/sessions',
    'idle_timeout' => Env::int('SESSION_IDLE_TIMEOUT', 1800),
    'absolute_timeout' => Env::int('SESSION_ABSOLUTE_TIMEOUT', 43200),
];
