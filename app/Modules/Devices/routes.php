<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Modules\Devices\DevicesController as D;

return static function (Router $router): void {
    $read = [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class];
    $write = [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class];

    $router->get('/api/v1/devices', [D::class, 'index'], $read);
    $router->post('/api/v1/devices', [D::class, 'store'], $write);
    $router->post('/api/v1/devices/{id:\d+}/pairing-code', [D::class, 'pairingCode'], $write);
    $router->post('/api/v1/devices/{id:\d+}/revoke', [D::class, 'revoke'], $write);
    $router->post('/api/v1/devices/{id:\d+}/delete', [D::class, 'remove'], $write);
    $router->post('/api/v1/devices/{id:\d+}/restore', [D::class, 'restore'], $write);
    $router->put('/api/v1/devices/{id:\d+}/kiosk', [D::class, 'kiosk'], $write); // Sprint 25
};
