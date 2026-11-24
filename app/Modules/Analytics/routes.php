<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Analytics\AnalyticsController as A;

return static function (Router $router): void {
    $read = [ReadSession::class, Backoffice::class];
    $router->get('/api/v1/analytics/{kind:[a-z]+}', [A::class, 'report'], $read);
    $router->get('/api/v1/accounting/daybook', [A::class, 'daybook'], $read);
    $router->get('/api/v1/accounting/detail', [A::class, 'detail'], $read);
    $router->get('/api/v1/activity', [A::class, 'activity'], $read);
    $router->get('/api/v1/activity/served', [A::class, 'served'], $read);
    $router->get('/api/v1/activity/presence', [A::class, 'presence'], $read);
    $router->get('/api/v1/activity/orders/{uuid:[0-9a-fA-F-]+}', [A::class, 'timeline'], $read);
    $router->get('/api/v1/archive/status', [A::class, 'archiveStatus'], $read);
    $router->get('/api/v1/archive/download', [A::class, 'archiveDownload'], $read);
};
