<?php

declare(strict_types=1);

use App\Core\Env;

return [
    // debug | info | notice | warning | error | critical
    'level' => Env::get('LOG_LEVEL', 'info'),
    'path' => dirname(__DIR__) . '/storage/logs',
];
