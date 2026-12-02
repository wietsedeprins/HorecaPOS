<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Middleware\CsrfMiddleware;
use App\Modules\Organization\DataController;
use App\Modules\Organization\LocationsController;
use App\Modules\Organization\LocationAdminController;
use App\Modules\Organization\SettingsController;
use App\Modules\Organization\SignupController;
use App\Modules\Organization\StartController;
use App\Modules\Organization\SetupController;

return static function (Router $router): void {
    // Eenmalige installatie (alleen met SETUP_TOKEN en zolang er geen organisatie is).
    $router->get('/setup', [SetupController::class, 'page']);
    $router->post('/api/v1/setup', [SetupController::class, 'run'], [StartSessionMiddleware::class, CsrfMiddleware::class]);

    // Sprint 10: volledige export en nulstelling (eigenaar).
    $router->get('/api/v1/organization/export', [DataController::class, 'export'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);
    $router->post('/api/v1/organization/reset', [DataController::class, 'reset'], [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class]);

    // Sprint 13: functies aan/uit.
    $router->get('/api/v1/organization/features', [SettingsController::class, 'features'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);
    $router->put('/api/v1/organization/features', [SettingsController::class, 'saveFeatures'], [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class]);

    // Btw-regime en naam op het ticket (live-sprint).
    $router->get('/api/v1/organization/settings', [SettingsController::class, 'show'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);
    $router->put('/api/v1/organization/settings', [SettingsController::class, 'update'], [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class]);

    $router->get('/api/v1/start', [StartController::class, 'index'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);

    // Zelf aanmelden (Sprint 10; uit tot de marktintroductie)
    $router->get('/api/v1/signup', [SignupController::class, 'info']);
    $router->post('/api/v1/signup', [SignupController::class, 'start'], [StartSessionMiddleware::class, CsrfMiddleware::class]);
    $router->post('/api/v1/signup/confirm', [SignupController::class, 'confirm'], [StartSessionMiddleware::class, CsrfMiddleware::class]);

    $router->get('/api/v1/locations', [LocationsController::class, 'index'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);
    // Sprint 17: vestigingen beheren (eigenaar).
    $router->get('/api/v1/organization/locations', [LocationAdminController::class, 'index'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);
    $router->post('/api/v1/organization/locations', [LocationAdminController::class, 'create'], [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class]);
    $router->put('/api/v1/organization/locations/{id:\d+}', [LocationAdminController::class, 'update'], [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class]);
    $router->post('/api/v1/organization/locations/{id:\d+}/{action:close|reopen|delete}', [LocationAdminController::class, 'action'], [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class]);
};
