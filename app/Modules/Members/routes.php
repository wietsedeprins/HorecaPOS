<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\RequireStaffMiddleware as Staff;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Members\MembersController as M;

/* Sprint 12: ledenbeheer. */
return static function (Router $router): void {
    $read = [ReadSession::class, Backoffice::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Backoffice::class];

    $router->get('/api/v1/members/settings', [M::class, 'settings'], $read);
    $router->put('/api/v1/members/settings', [M::class, 'saveSettings'], $write);
    $router->get('/api/v1/members/report', [M::class, 'report'], $read);
    $router->get('/api/v1/members/export', [M::class, 'export'], $read);
    $router->post('/api/v1/members/cards', [M::class, 'cards'], $write);
    $router->post('/api/v1/members/import', [M::class, 'import'], $write);
    $router->get('/api/v1/members', [M::class, 'index'], $read);
    $router->post('/api/v1/members', [M::class, 'create'], $write);
    $router->get('/api/v1/members/{id:\d+}', [M::class, 'show'], $read);
    $router->put('/api/v1/members/{id:\d+}', [M::class, 'update'], $write);
    $router->post('/api/v1/members/{id:\d+}/leave', [M::class, 'leave'], $write);
    $router->post('/api/v1/members/{id:\d+}/anonymize', [M::class, 'anonymize'], $write);
    $router->post('/api/v1/members/{id:\d+}/card', [M::class, 'newCard'], $write);
    $router->post('/api/v1/members/{id:\d+}/tokens', [M::class, 'correct'], $write);

    // Kassa
    $router->get('/api/v1/pos/members', [M::class, 'posSearch'], [ReadSession::class, Device::class, Staff::class]);
    $router->post('/api/v1/pos/members', [M::class, 'posCreate'], [ReadSession::class, CsrfMiddleware::class, Device::class, Staff::class]);
};
