<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as Backoffice;
use App\Middleware\RequirePlatformUserMiddleware as PlatformUser;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Middleware\StartWritableSessionMiddleware as WriteSession;
use App\Modules\Platform\PlatformController as P;
use App\Modules\Platform\SupportController as S;

/* Sprint 10: platformbeheer (eigen accounts) en tijdelijke toegang voor ondersteuning. */
return static function (Router $router): void {
    $write = [WriteSession::class, CsrfMiddleware::class];
    // Sprint 12b: eerste platformbeheerder via de browser (eenmalig, met PLATFORM_SETUP_TOKEN).
    $router->get('/platform/setup', [\App\Modules\Platform\PlatformSetupController::class, 'page']);
    $router->post('/api/v1/platform/setup', [\App\Modules\Platform\PlatformSetupController::class, 'run'], [ReadSession::class, CsrfMiddleware::class]);
    $router->post('/api/v1/platform/login', [P::class, 'login'], $write);
    $router->post('/api/v1/platform/mfa/enroll', [P::class, 'enroll'], $write);
    $router->post('/api/v1/platform/mfa/verify', [P::class, 'verify'], $write);
    $router->post('/api/v1/platform/logout', [P::class, 'logout'], $write);
    $router->get('/api/v1/platform/me', [P::class, 'me'], [WriteSession::class, PlatformUser::class]);
    $router->get('/api/v1/platform/organizations', [P::class, 'organizations'], [WriteSession::class, PlatformUser::class]);
    $router->post('/api/v1/platform/organizations/{id:\d+}/{action:complimentary|module-qr-free|extend-trial|block|unblock|locations|kiosk}', [P::class, 'act'], [WriteSession::class, CsrfMiddleware::class, PlatformUser::class]);
    $router->post('/api/v1/platform/demo', [P::class, 'demo'], [WriteSession::class, CsrfMiddleware::class, PlatformUser::class]);
    $router->post('/api/v1/platform/organizations/{id:\d+}/delete', [P::class, 'delete'], [WriteSession::class, CsrfMiddleware::class, PlatformUser::class]);
    $router->get('/api/v1/platform/organizations/{id:\d+}/support', [P::class, 'support'], [WriteSession::class, PlatformUser::class]);
    $router->get('/api/v1/platform/invoices', [P::class, 'invoices'], [WriteSession::class, PlatformUser::class]);
    $router->get('/api/v1/platform/invoices/{id:\d+}', [P::class, 'invoice'], [WriteSession::class, PlatformUser::class]);
    $router->post('/api/v1/platform/invoices/{id:\d+}/credit', [P::class, 'credit'], [WriteSession::class, CsrfMiddleware::class, PlatformUser::class]);
    $router->get('/api/v1/platform/launch', [P::class, 'launch'], [WriteSession::class, PlatformUser::class]);
    $router->post('/api/v1/platform/launch/{action:test-mail|backup}', [P::class, 'launchAction'], [WriteSession::class, CsrfMiddleware::class, PlatformUser::class]);
    // Sprint 20: back-ups en bewaking.
    $router->get('/api/v1/platform/backups', [P::class, 'backups'], [WriteSession::class, PlatformUser::class]);
    $router->post('/api/v1/platform/backups', [P::class, 'backupStart'], [WriteSession::class, CsrfMiddleware::class, PlatformUser::class]);
    $router->post('/api/v1/platform/backups/{id:\d+}/step', [P::class, 'backupStep'], [WriteSession::class, CsrfMiddleware::class, PlatformUser::class]);
    $router->get('/api/v1/platform/backups/{id:\d+}/download', [P::class, 'backupDownload'], [WriteSession::class, PlatformUser::class]);
    $router->get('/api/v1/platform/monitor', [P::class, 'monitor'], [WriteSession::class, PlatformUser::class]);
    $router->get('/api/v1/platform/audit', [P::class, 'audit'], [WriteSession::class, PlatformUser::class]);

    // Vereniging: toegang voor ondersteuning (eigenaar)
    $router->get('/api/v1/support', [S::class, 'show'], [ReadSession::class, Backoffice::class]);
    $router->post('/api/v1/support', [S::class, 'grant'], [ReadSession::class, CsrfMiddleware::class, Backoffice::class]);
    $router->delete('/api/v1/support', [S::class, 'revoke'], [ReadSession::class, CsrfMiddleware::class, Backoffice::class]);
};
