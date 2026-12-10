<?php

declare(strict_types=1);

use App\Core\Router;
use App\Middleware\CsrfMiddleware;
use App\Middleware\RequireBackofficeUserMiddleware;
use App\Middleware\StartSessionMiddleware;
use App\Modules\Users\UsersController as U;

return static function (Router $router): void {
    $read = [StartSessionMiddleware::class, RequireBackofficeUserMiddleware::class];
    $write = [StartSessionMiddleware::class, CsrfMiddleware::class, RequireBackofficeUserMiddleware::class];

    $router->group('/api/v1/users', [], static function (Router $r) use ($read, $write): void {
        $r->get('/', [U::class, 'index'], $read);
        $r->post('/', [U::class, 'store'], $write);
        $r->patch('/{id:\d+}', [U::class, 'update'], $write);
        $r->put('/{id:\d+}/password', [U::class, 'setPassword'], $write);
        $r->put('/{id:\d+}/pin', [U::class, 'setPin'], $write);
        $r->post('/{id:\d+}/pin-unlock', [U::class, 'unlockPin'], $write); // Sprint 18
        $r->put('/{id:\d+}/valid-until', [U::class, 'setValidUntil'], $write);
        $r->put('/{id:\d+}/roles', [U::class, 'setRoles'], $write);
        $r->post('/{id:\d+}/disable', [U::class, 'disable'], $write);
        $r->post('/{id:\d+}/enable', [U::class, 'enable'], $write);
        $r->post('/{id:\d+}/anonymize', [U::class, 'anonymize'], $write);
        $r->post('/{id:\d+}/delete', [U::class, 'remove'], $write);
        $r->post('/{id:\d+}/restore', [U::class, 'restore'], $write);
        $r->post('/{id:\d+}/mfa/reset', [U::class, 'resetMfa'], $write);
    });
};
