<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Modules\Billing\BillingController as B;

/* Sprint 10: abonnement via Mollie. */
return static function (Router $router): void {
    $router->get('/api/v1/billing', [B::class, 'show'], [ReadSession::class, Backoffice::class]);
    $router->post('/api/v1/billing/start', [B::class, 'start'], [ReadSession::class, CsrfMiddleware::class, Backoffice::class]);
    $router->post('/api/v1/billing/cancel', [B::class, 'cancel'], [ReadSession::class, CsrfMiddleware::class, Backoffice::class]);
    $router->post('/api/v1/billing/modules/qr', [B::class, 'qrModule'], [ReadSession::class, CsrfMiddleware::class, Backoffice::class]);
    $router->post('/api/v1/webhooks/billing', [B::class, 'webhook']);
    // Sprint 11: facturen en facturatiegegevens
    $router->get('/api/v1/billing/invoices', [B::class, 'invoices'], [ReadSession::class, Backoffice::class]);
    $router->get('/api/v1/billing/invoices/{id:\d+}', [B::class, 'invoice'], [ReadSession::class, Backoffice::class]);
    $router->put('/api/v1/billing/details', [B::class, 'details'], [ReadSession::class, CsrfMiddleware::class, Backoffice::class]);
};
