<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Modules\Audit\AuditController;

return static function (Router $router): void {
    $router->get('/api/v1/audit', [AuditController::class, 'index'], [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class]);
};
