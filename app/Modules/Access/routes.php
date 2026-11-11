<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Modules\Access\RolesController;

return static function (Router $router): void {
    $read = [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class];
    $write = [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class];

    $router->get('/api/v1/roles', [RolesController::class, 'index'], $read);
    $router->post('/api/v1/roles', [RolesController::class, 'store'], $write);
    $router->put('/api/v1/roles/{id:\d+}', [RolesController::class, 'update'], $write);
};
