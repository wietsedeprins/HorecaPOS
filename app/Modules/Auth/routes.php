<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware as User;
use App\Middleware\RequireDeviceMiddleware as Device;
use App\Middleware\StartSessionMiddleware as ReadSession;
use App\Middleware\StartWritableSessionMiddleware as WriteSession;
use App\Modules\Auth\AuthController;
use App\Modules\Auth\DeviceController;
use App\Modules\Auth\RecoveryController;

return static function (Router $router): void {
    $router->group('/api/v1', [], static function (Router $r): void {
        // Back-office
        $r->get('/auth/csrf', [AuthController::class, 'csrf'], [WriteSession::class]);
        $r->post('/auth/login', [AuthController::class, 'login'], [WriteSession::class, CsrfMiddleware::class]);
        $r->post('/auth/logout', [AuthController::class, 'logout'], [WriteSession::class, CsrfMiddleware::class]);
        $r->get('/auth/me', [AuthController::class, 'me'], [ReadSession::class, User::class]);
        $r->post('/auth/mfa/verify', [AuthController::class, 'mfaVerify'], [WriteSession::class, CsrfMiddleware::class]);
        $r->post('/auth/mfa/enroll', [AuthController::class, 'mfaEnrollStart'], [WriteSession::class, CsrfMiddleware::class]);
        $r->post('/auth/mfa/enroll/confirm', [AuthController::class, 'mfaEnrollConfirm'], [WriteSession::class, CsrfMiddleware::class]);
        $r->post('/auth/mfa/recovery-codes', [AuthController::class, 'mfaRecoveryCodes'], [ReadSession::class, CsrfMiddleware::class, User::class]);
        $r->put('/auth/password', [AuthController::class, 'changePassword'], [WriteSession::class, CsrfMiddleware::class, User::class]);
        $r->put('/auth/pin', [AuthController::class, 'changePin'], [WriteSession::class, CsrfMiddleware::class, User::class]);
        // Wachtwoord vergeten (Sprint 10)
        $r->post('/auth/password/forgot', [RecoveryController::class, 'forgot'], [ReadSession::class, CsrfMiddleware::class]);
        $r->get('/auth/password/reset', [RecoveryController::class, 'check'], [ReadSession::class]);
        $r->post('/auth/password/reset', [RecoveryController::class, 'reset'], [ReadSession::class, CsrfMiddleware::class]);

        // Toestel
        $r->post('/device/pair', [DeviceController::class, 'pair'], [ReadSession::class, CsrfMiddleware::class]);
        $r->get('/device', [DeviceController::class, 'show'], [ReadSession::class, Device::class]);
        $r->get('/device/staff', [DeviceController::class, 'staffCurrent'], [ReadSession::class, Device::class]);
        $r->post('/device/staff/login', [DeviceController::class, 'staffLogin'], [WriteSession::class, CsrfMiddleware::class, Device::class]);
        $r->post('/device/staff/lock', [DeviceController::class, 'staffLock'], [WriteSession::class, CsrfMiddleware::class, Device::class]);
    });
};
