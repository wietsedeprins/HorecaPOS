<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Terminals\TerminalsController as T;

return static function (Router $router): void {
    $uuid = '{uuid:[0-9a-fA-F-]+}';
    // Kassa.
    $read = [ReadSession::class, Device::class, Staff::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class];
    $router->get('/api/v1/pos/terminal', [T::class, 'info'], $read);
    $router->post('/api/v1/pos/terminal-payments', [T::class, 'start'], $write);
    $router->get("/api/v1/pos/terminal-payments/$uuid", [T::class, 'show'], $read);
    $router->post("/api/v1/pos/terminal-payments/$uuid/cancel", [T::class, 'cancel'], $write);

    // Webhook van SumUp: geen sessie of CSRF; het geheim staat in de URL (H5).
    $router->post('/api/v1/webhooks/sumup/{token:[A-Za-z0-9_-]+}', [T::class, 'webhook']);
    $router->post('/api/v1/webhooks/mollie/{token:[A-Za-z0-9_-]+}', [T::class, 'webhook']);

    // Beheer.
    $bRead = [ReadSession::class, Backoffice::class];
    $bWrite = [ReadSession::class, CsrfMiddleware::class, Backoffice::class];
    $router->get('/api/v1/terminals', [T::class, 'index'], $bRead);
    $router->put('/api/v1/terminals/provider', [T::class, 'saveProvider'], $bWrite);
    $router->put('/api/v1/terminals/qr-key', [T::class, 'saveQrKey'], $bWrite); // Sprint 26: Mollie voor QR op de kiosk
    $router->post('/api/v1/terminals/test', [T::class, 'test'], $bWrite);
    $router->post('/api/v1/terminals', [T::class, 'pair'], $bWrite);
    $router->put('/api/v1/terminals/assign', [T::class, 'assign'], $bWrite);
    $router->get('/api/v1/terminals/{id:\d+}/status', [T::class, 'status'], $bRead);
    $router->delete('/api/v1/terminals/{id:\d+}', [T::class, 'remove'], $bWrite);
    $router->post('/api/v1/terminal-payments/{id:\d+}/resolve', [T::class, 'resolve'], $bWrite);
};
