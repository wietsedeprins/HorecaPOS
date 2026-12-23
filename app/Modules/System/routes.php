<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\System\HealthController;
use App\Modules\System\HelpController;
use App\Modules\System\HomeController;
use App\Modules\System\PagesController;

return static function (Router $router): void {
    $router->get('/', [HomeController::class, '__invoke']);
    $router->get('/robots.txt', [HomeController::class, 'robots']);
    // Sprint 15: startpagina in het Frans en Engels.
    $router->get('/fr', [HomeController::class, 'fr']);
    $router->get('/en', [HomeController::class, 'en']);
    $router->get('/help', [HelpController::class, 'index']);
    $router->get('/help/{slug:[a-z0-9-]+}', [HelpController::class, 'show']);
    $router->get('/beheer', [PagesController::class, 'beheer']);
    $router->get('/koppelen', [PagesController::class, 'koppelen']);
    $router->get('/aanmelden', [PagesController::class, 'aanmelden']);
    $router->get('/platform', [PagesController::class, 'platform']);
    $router->get('/factuur', [PagesController::class, 'factuur']);
    $router->get('/lidkaarten', [PagesController::class, 'lidkaarten']);
    $router->get('/juridisch/{doc:[a-z]+}', [PagesController::class, 'juridisch']);
    $router->get('/kassa', [PagesController::class, 'kassa']);
    $router->get('/kassa-sw', [PagesController::class, 'serviceWorker']); // Sprint 21A (zonder .js: werkt ook op servers die .js-adressen niet doorgeven)
    $router->get('/kds', [PagesController::class, 'kds']);
    $router->get('/kiosk', [PagesController::class, 'kiosk']); // Sprint 25
    $router->get('/betaald', [PagesController::class, 'betaald']); // Sprint 26: na de QR-betaling op de gsm
    // Sprint 14: bestellen via de QR-code op de tafel (gast, geen account).
    $router->get('/t/{token:[A-Za-z0-9_-]+}', [PagesController::class, 'gast']);
    $router->get('/qr-kaarten', [PagesController::class, 'qrKaarten']);

    // Healthcheck staat bewust buiten /api/v1: stabiel adres voor monitoring.
    $router->get('/api/health', [HealthController::class, '__invoke']);
};
