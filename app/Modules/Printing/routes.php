<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Printing\PrintingController as P;

return static function (Router $router): void {
    // Print-bridge (toestel zonder medewerker).
    // Sprint 16: Epson Server Direct Print (de printer zelf, zonder sessie of cookies).
    $router->post('/api/v1/print/sdp/{token:[A-Za-z0-9_-]+}', [P::class, 'directPrint']);
    $router->post('/api/v1/print/bridge/poll', [P::class, 'poll'], [ReadSession::class, CsrfMiddleware::class, Device::class]);
    $router->post('/api/v1/print/bridge/jobs/{id:\d+}/result', [P::class, 'result'], [ReadSession::class, CsrfMiddleware::class, Device::class]);

    // Kassa en keukenscherm.
    $router->get('/api/v1/pos/printers/status', [P::class, 'status'], [ReadSession::class, Device::class]);
    $router->post('/api/v1/pos/printers/{id:\d+}/retry', [P::class, 'retry'], [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class]);
    $router->post('/api/v1/pos/sends/{id:\d+}/print', [P::class, 'reprintSend'], [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class]);

    // Back-office.
    $read = [ReadSession::class, Backoffice::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Backoffice::class];
    $router->get('/api/v1/printers', [P::class, 'index'], $read);
    $router->post('/api/v1/printers', [P::class, 'save'], $write);
    $router->put('/api/v1/printers/{id:\d+}', [P::class, 'save'], $write);
    $router->put('/api/v1/print-routes', [P::class, 'route'], $write);
    $router->post('/api/v1/printers/{id:\d+}/test', [P::class, 'test'], $write);
    $router->post('/api/v1/printers/{id:\d+}/retry', [P::class, 'adminRetry'], $write);
    $router->post('/api/v1/printers/{id:\d+}/direct-token', [P::class, 'directToken'], $write);
};
