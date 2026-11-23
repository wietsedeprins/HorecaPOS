<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Stock\StockController as S;

return static function (Router $router): void {
    $read = [ReadSession::class, Backoffice::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Backoffice::class];
    $router->get('/api/v1/stock', [S::class, 'index'], $read);
    $router->get('/api/v1/stock/csv', [S::class, 'csv'], $read);
    $router->get('/api/v1/stock/movements', [S::class, 'movements'], $read);
    $router->post('/api/v1/stock/products/{id:\d+}/delivery', [S::class, 'delivery'], $write);
    $router->post('/api/v1/stock/products/{id:\d+}/count', [S::class, 'count'], $write);
    $router->put('/api/v1/stock/products/{id:\d+}', [S::class, 'settings'], $write);
    $router->put('/api/v1/stock/variants/{id:\d+}', [S::class, 'factor'], $write);

    // Kassa: melding bij weinig voorraad.
    $router->get('/api/v1/pos/stock/low', [S::class, 'low'], [ReadSession::class, Device::class, Staff::class]);
};
