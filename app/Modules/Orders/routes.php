<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Orders\PosController as P;

return static function (Router $router): void {
    $read = [ReadSession::class, Device::class, Staff::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class];
    // Router-constraints mogen geen accolades bevatten; de service valideert de UUID volledig.
    $uuid = '{uuid:[0-9a-fA-F-]+}';

    $router->get('/api/v1/pos/floor', [P::class, 'floor'], $read);
    $router->get('/api/v1/pos/favorites', [P::class, 'favorites'], $read);
    // Sprint 18: printers, terminal en lage voorraad in één aanvraag (met ETag).
    $router->get('/api/v1/pos/status', [\App\Modules\Orders\PosStatusController::class, 'status'], $read);
    $router->get("/api/v1/pos/orders/$uuid", [P::class, 'show'], $read);
    $router->post("/api/v1/pos/orders/$uuid/sends", [P::class, 'send'], $write);
    $router->post("/api/v1/pos/orders/$uuid/cancel", [P::class, 'cancel'], $write);
    $router->post("/api/v1/pos/orders/$uuid/move", [P::class, 'move'], $write);
    $router->post("/api/v1/pos/orders/$uuid/member", [P::class, 'member'], $write);
    $router->post("/api/v1/pos/orders/$uuid/merge", [P::class, 'merge'], $write);
    $router->post("/api/v1/pos/orders/$uuid/label", [P::class, 'label'], $write);
    $router->post("/api/v1/pos/orders/$uuid/split", [P::class, 'split'], $write);
    $router->post("/api/v1/pos/orders/$uuid/move-lines", [P::class, 'moveLines'], $write);
    $router->post('/api/v1/pos/lines/{id:\d+}/void', [P::class, 'voidLine'], $write);
    $router->post('/api/v1/pos/sends/{id:\d+}/status', [P::class, 'sendStatus'], $write);
    // Sprint 21A: wachtrij van een kassa die zonder internet werkte.
    $router->post('/api/v1/pos/offline', [\App\Modules\Orders\OfflineController::class, 'sync'], $write);

    // Keukenscherm: bord zonder PIN zichtbaar (toestel hangt in de keuken), status wijzigen met PIN.
    $router->get('/api/v1/kds', [P::class, 'kds'], [ReadSession::class, Device::class]);
    $router->post('/api/v1/kds/sends/{id:\d+}/status', [P::class, 'sendStatus'], $write);
};
