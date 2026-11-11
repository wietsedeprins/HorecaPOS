<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\System\HealthController;
use App\Modules\System\HomeController;

return static function (Router $router): void {
    $router->get('/', [HomeController::class, '__invoke']);

    // Healthcheck staat bewust buiten /api/v1: stabiel adres voor monitoring.
    $router->get('/api/health', [HealthController::class, '__invoke']);
};
