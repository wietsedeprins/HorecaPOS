<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Deposits\DepositController as D;

return static function (Router $router): void {
    // Kassa
    $router->post('/api/v1/pos/deposits/returns', [D::class, 'giveBack'], [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class]);

    // Beheer
    $read = [ReadSession::class, Backoffice::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Backoffice::class];
    $router->get('/api/v1/deposits', [D::class, 'index'], $read);
    $router->post('/api/v1/deposits/write-off', [D::class, 'writeOff'], $write);
    $router->get('/api/v1/empties', [D::class, 'empties'], $read);
    $router->post('/api/v1/empties', [D::class, 'emptiesMove'], $write);
    $router->post('/api/v1/suppliers', [D::class, 'supplierCreate'], $write);
    $router->put('/api/v1/suppliers/{id:\d+}', [D::class, 'supplierUpdate'], $write);
};
