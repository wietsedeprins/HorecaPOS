<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Kiosk\KioskController as K;

return static function (Router $router): void {
    // Sprint 25: kiosk (gekoppeld toestel van het type kiosk; geen personeel, geen PIN).
    $read = [ReadSession::class, Device::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Device::class];
    $uuid = '{uuid:[0-9a-fA-F-]+}';
    $router->get('/api/v1/kiosk', [K::class, 'state'], $read);
    $router->get('/api/v1/kiosk/img/{id:\d+}', [K::class, 'image'], $read);
    $router->post('/api/v1/kiosk/orders', [K::class, 'create'], $write);
    $router->get("/api/v1/kiosk/orders/$uuid", [K::class, 'show'], $read);
    $router->post("/api/v1/kiosk/orders/$uuid/cancel", [K::class, 'cancel'], $write);
};
