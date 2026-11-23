<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Modules\Organization\LocationsController;
use App\Modules\Organization\SettingsController;
use App\Modules\Organization\StartController;
use App\Modules\Organization\SetupController;

return static function (Router $router): void {
    // Eenmalige installatie (alleen met SETUP_TOKEN en zolang er geen organisatie is).
    $router->get('/setup', [SetupController::class, 'page']);
    $router->post('/api/v1/setup', [SetupController::class, 'run'], [StartSessionMiddleware::class, CsrfMiddleware::class]);

    // Btw-regime en naam op het ticket (live-sprint).
    $router->get('/api/v1/organization/settings', [SettingsController::class, 'show'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);
    $router->put('/api/v1/organization/settings', [SettingsController::class, 'update'], [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class]);

    $router->get('/api/v1/start', [StartController::class, 'index'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);

    $router->get('/api/v1/locations', [LocationsController::class, 'index'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);
};
