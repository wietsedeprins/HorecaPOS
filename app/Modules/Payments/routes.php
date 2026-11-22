<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Payments\PaymentsController as P;

return static function (Router $router): void {
    $read = [ReadSession::class, Device::class, Staff::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class];

    $router->get('/api/v1/pos/tickets', [P::class, 'tickets'], $read);
    $router->post('/api/v1/pos/tickets', [P::class, 'pay'], $write);
    $router->post('/api/v1/pos/tickets/proforma', [P::class, 'proforma'], $write);
    $router->get('/api/v1/pos/tickets/{id:\d+}', [P::class, 'ticket'], $read);
    $router->post('/api/v1/pos/tickets/{id:\d+}/refund', [P::class, 'refund'], $write);
    $router->post('/api/v1/pos/tickets/{id:\d+}/print', [P::class, 'printTicket'], $write);
    $router->post('/api/v1/pos/reports/print', [P::class, 'printReport'], $write);

    $router->get('/api/v1/pos/cash', [P::class, 'cash'], $read);
    $router->post('/api/v1/pos/cash/open', [P::class, 'cashOpen'], $write);
    $router->post('/api/v1/pos/cash/movements', [P::class, 'cashMovement'], $write);
    $router->post('/api/v1/pos/cash/close', [P::class, 'cashClose'], $write);

    $router->get('/api/v1/pos/reports/x', [P::class, 'x'], $read);
    $router->post('/api/v1/pos/reports/z', [P::class, 'z'], $write);
};
