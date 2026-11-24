<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Club\ClubController as C;

/* Sprint 9: drankkaart, evenementen, ledenprijzen, vrijwilligers en kasboek. */
return static function (Router $router): void {
    $read = [ReadSession::class, Backoffice::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Backoffice::class];

    $router->get('/api/v1/club/settings', [C::class, 'settings'], $read);
    $router->put('/api/v1/club/settings', [C::class, 'saveSettings'], $write);
    $router->post('/api/v1/club/cash-categories', [C::class, 'createCategory'], $write);
    $router->put('/api/v1/club/cash-categories/{id:\d+}', [C::class, 'updateCategory'], $write);
    $router->get('/api/v1/club/cashbook', [C::class, 'cashbook'], $read);

    $router->get('/api/v1/events', [C::class, 'events'], $read);
    $router->post('/api/v1/events', [C::class, 'createEvent'], $write);
    $router->get('/api/v1/events/{id:\d+}', [C::class, 'event'], $read);
    $router->put('/api/v1/events/{id:\d+}', [C::class, 'updateEvent'], $write);
    $router->delete('/api/v1/events/{id:\d+}', [C::class, 'deleteEvent'], $write);
    $router->post('/api/v1/events/{id:\d+}/activate', [C::class, 'activateEvent'], $write);
    $router->put('/api/v1/events/{id:\d+}/prices', [C::class, 'eventPrices'], $write);
    $router->post('/api/v1/events/{id:\d+}/costs', [C::class, 'addCost'], $write);
    $router->delete('/api/v1/events/{id:\d+}/costs/{costId:\d+}', [C::class, 'deleteCost'], $write);
    $router->get('/api/v1/events/{id:\d+}/report', [C::class, 'eventReport'], $read);

    // Kassa
    $staff = [ReadSession::class, Device::class, Staff::class];
    $router->get('/api/v1/pos/cash/categories', [C::class, 'posCategories'], $staff);
    $router->post('/api/v1/pos/volunteers', [C::class, 'posVolunteer'], [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class]);
};
