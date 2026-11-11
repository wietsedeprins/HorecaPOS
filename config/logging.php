<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // debug | info | notice | warning | error | critical
    'level' => Env::get('LOG_LEVEL', 'info'),
    'path' => dirname(__DIR__) . '/storage/logs',
    // Bewaartermijn in dagen (0 = onbeperkt). Opruimen gebeurt automatisch zonder cron.
    'retention_days' => Env::int('LOG_RETENTION_DAYS', 30),
];
