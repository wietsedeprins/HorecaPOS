<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\RequireDeviceMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Modules\Catalog\CatalogController as C;

return static function (Router $router): void {
    $read = [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class];
    $write = [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class];

    $router->group('/api/v1/catalog', [], static function (Router $r) use ($read, $write): void {
        $r->get('/admin', [C::class, 'admin'], $read);
        $r->post('/areas', [C::class, 'createArea'], $write);
        $r->put('/areas/{id:\d+}', [C::class, 'updateArea'], $write);
        $r->post('/categories', [C::class, 'createCategory'], $write);
        $r->put('/categories/{id:\d+}', [C::class, 'updateCategory'], $write);
        $r->post('/products', [C::class, 'createProduct'], $write);
        $r->put('/products/{id:\d+}', [C::class, 'updateProduct'], $write);
        $r->put('/products/{id:\d+}/image', [C::class, 'productImage'], $write); // Sprint 25
        $r->get('/products/{id:\d+}/image', [C::class, 'productImageFile'], $read);
        $r->post('/products/{id:\d+}/archive', [C::class, 'archiveProduct'], $write);
        $r->post('/products/{id:\d+}/restore', [C::class, 'restoreProduct'], $write);
        $r->post('/modifier-groups', [C::class, 'createModifierGroup'], $write);
        $r->put('/modifier-groups/{id:\d+}', [C::class, 'updateModifierGroup'], $write);
        $r->put('/variants/{variantId:\d+}/locations/{locationId:\d+}', [C::class, 'locationSetting'], $write);
        $r->post('/import', [C::class, 'import'], $write);
        // Sprint 13: verwijderen en terughalen
        $r->post('/{kind:products|categories|modifier-groups|areas}/{id:\d+}/delete', [C::class, 'remove'], $write);
        $r->post('/{kind:products|categories|modifier-groups|areas}/{id:\d+}/restore', [C::class, 'restore'], $write);
    });

    // Toestellen: catalogus ophalen (ETag) en uitverkocht zetten door een aangemelde medewerker.
    $router->get('/api/v1/catalog', [C::class, 'device'], [StartSessionMiddleware::class, RequireDeviceMiddleware::class]);
    $router->post('/api/v1/device/catalog/variants/{variantId:\d+}/availability', [C::class, 'deviceAvailability'], [StartSessionMiddleware::class, CsrfMiddleware::class, RequireDeviceMiddleware::class]);
};
