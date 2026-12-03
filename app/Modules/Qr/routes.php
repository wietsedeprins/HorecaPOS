<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Qr\QrController as Q;

return static function (Router $router): void {
    // Gast: geen sessie en geen cookies; de code in de link bepaalt de tafel.
    $token = '{token:[A-Za-z0-9_-]+}';
    $router->get("/api/v1/guest/$token/menu", [Q::class, 'menu']);
    $router->post("/api/v1/guest/$token/orders", [Q::class, 'place']);
    $router->get("/api/v1/guest/$token/orders/{id:[A-Za-z0-9_-]+}", [Q::class, 'status']);

    // Kassa.
    $router->get('/api/v1/pos/guest-orders', [Q::class, 'posList'], [ReadSession::class, Device::class, Staff::class]);
    $router->post('/api/v1/pos/guest-orders/{id:\d+}/accept', [Q::class, 'posAccept'], [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class]);
    $router->post('/api/v1/pos/guest-orders/{id:\d+}/reject', [Q::class, 'posReject'], [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class]);

    // Beheer.
    $read = [ReadSession::class, Backoffice::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Backoffice::class];
    $router->get('/api/v1/qr', [Q::class, 'admin'], $read);
    $router->put('/api/v1/qr/settings', [Q::class, 'settings'], $write);
    $router->put('/api/v1/qr/tables/{id:\d+}', [Q::class, 'table'], $write);
    $router->post('/api/v1/qr/tables/{id:\d+}/new-code', [Q::class, 'newCode'], $write);
    $router->post('/api/v1/qr/new-codes', [Q::class, 'newCodes'], $write);
    $router->post('/api/v1/qr/cards', [Q::class, 'cards'], $write);
    // Sprint 15: QR-punten zonder tafel.
    $router->post('/api/v1/qr/points', [Q::class, 'createPoint'], $write);
    $router->put('/api/v1/qr/points/{id:\d+}', [Q::class, 'updatePoint'], $write);
    $router->post('/api/v1/qr/points/{id:\d+}/new-code', [Q::class, 'newPointCode'], $write);
};
