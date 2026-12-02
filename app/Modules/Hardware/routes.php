<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequirePlatformUserMiddleware as PlatformUser;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Middleware\StartWritableSessionMiddleware as WriteSession;
use App\Modules\Hardware\HardwareController as H;
use App\Modules\Hardware\HardwarePageController as Page;

/* Sprint 16: hardware (aanraden, kopen, huren), aanvragen via de website, platformbeheer. */
return static function (Router $router): void {
    // Website (geen sessie, geen cookies).
    $router->get('/hardware', [Page::class, 'nl']);
    $router->get('/fr/hardware', [Page::class, 'fr']);
    $router->get('/en/hardware', [Page::class, 'en']);
    $router->get('/hardware/img/{id:\d+}', [H::class, 'image']);
    $router->get('/api/v1/hardware/catalog', [H::class, 'catalog']);
    $router->post('/api/v1/hardware/requests', [H::class, 'request']);
    $router->post('/api/v1/webhooks/hardware', [H::class, 'webhook']);

    // Beheer.
    $read = [ReadSession::class, Backoffice::class];
    $write = [ReadSession::class, CsrfMiddleware::class, Backoffice::class];
    $router->get('/api/v1/hardware', [H::class, 'show'], $read);
    $router->get('/api/v1/hardware/periods', [H::class, 'periods'], $read);
    $router->post('/api/v1/hardware/orders', [H::class, 'order'], $write);
    $router->post('/api/v1/hardware/orders/{id:\d+}/cancel', [H::class, 'cancelOrder'], $write);
    $router->post('/api/v1/hardware/rentals', [H::class, 'rent'], $write);
    $router->post('/api/v1/hardware/rentals/{id:\d+}/cancel', [H::class, 'cancelRental'], $write);

    // Platformbeheer.
    $pRead = [WriteSession::class, PlatformUser::class];
    $pWrite = [WriteSession::class, CsrfMiddleware::class, PlatformUser::class];
    $router->get('/api/v1/platform/hardware', [H::class, 'admin'], $pRead);
    $router->post('/api/v1/platform/hardware/products', [H::class, 'saveProduct'], $pWrite);
    $router->put('/api/v1/platform/hardware/products/{id:\d+}', [H::class, 'saveProduct'], $pWrite);
    $router->put('/api/v1/platform/hardware/products/{id:\d+}/image', [H::class, 'productImage'], $pWrite);
    $router->post('/api/v1/platform/hardware/bundles', [H::class, 'saveBundle'], $pWrite);
    $router->put('/api/v1/platform/hardware/bundles/{id:\d+}', [H::class, 'saveBundle'], $pWrite);
    $router->post('/api/v1/platform/hardware/units', [H::class, 'saveUnit'], $pWrite);
    $router->put('/api/v1/platform/hardware/units/{id:\d+}', [H::class, 'saveUnit'], $pWrite);
    $router->post('/api/v1/platform/hardware/requests/{id:\d+}/handled', [H::class, 'handled'], $pWrite);
    $router->post('/api/v1/platform/hardware/orders/{id:\d+}/{action:ship|deliver|cancel}', [H::class, 'orderAction'], $pWrite);
    $router->post('/api/v1/platform/hardware/rentals/{id:\d+}/{action:out|returned|close|cancel}', [H::class, 'rentalAction'], $pWrite);
};
