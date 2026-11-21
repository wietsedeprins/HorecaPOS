<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Modules\Floor\FloorController as F;

return static function (Router $router): void {
    $read = [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class];
    $write = [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class];

    $router->get('/api/v1/floor', [F::class, 'index'], $read);
    $router->post('/api/v1/floor/areas', [F::class, 'createArea'], $write);
    $router->put('/api/v1/floor/areas/{id:\d+}', [F::class, 'updateArea'], $write);
    $router->post('/api/v1/floor/tables', [F::class, 'createTable'], $write);
    $router->put('/api/v1/floor/tables/{id:\d+}', [F::class, 'updateTable'], $write);
    $router->post('/api/v1/floor/tables/bulk', [F::class, 'bulkTables'], $write);
    $router->put('/api/v1/locations/{id:\d+}/settings', [F::class, 'locationSettings'], $write);
    $router->get('/api/v1/devices/{id:\d+}/production-areas', [F::class, 'deviceAreas'], $read);
    $router->put('/api/v1/devices/{id:\d+}/production-areas', [F::class, 'deviceAreas'], $write);
};
