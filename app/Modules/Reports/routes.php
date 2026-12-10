<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Modules\Reports\ReportsController as R;

return static function (Router $router): void {
    $read = [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class];
    $write = [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class];

    $router->get('/api/v1/reports/x', [R::class, 'x'], $read);
    $router->get('/api/v1/reports/z', [R::class, 'zList'], $read);
    $router->get('/api/v1/reports/z/{id:\d+}', [R::class, 'zShow'], $read);
    $router->get('/api/v1/reports/z/{id:\d+}/csv', [R::class, 'zCsv'], $read);
    $router->get('/api/v1/tickets', [R::class, 'tickets'], $read);
    $router->get('/api/v1/tickets/{id:\d+}', [R::class, 'ticket'], $read);
    $router->post('/api/v1/journal/verify', [R::class, 'verify'], $write);
    // Sprint 21A: offline verkopen met een opmerking of die niet geboekt konden worden.
    $router->get('/api/v1/offline-issues', [\App\Modules\Reports\OfflineIssuesController::class, 'index'], $read);
    $router->post('/api/v1/offline-issues/{id:\d+}/resolve', [\App\Modules\Reports\OfflineIssuesController::class, 'resolve'], $write);
};
