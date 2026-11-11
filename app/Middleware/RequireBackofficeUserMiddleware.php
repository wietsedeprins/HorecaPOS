<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\Permission;
use App\Modules\Auth\BackofficeAuth;

/**
 * Vereist een aangemelde back-office-gebruiker met backoffice.access.
 * Zet het AuthContext-object als request-attribuut "auth".
 */
final class RequireBackofficeUserMiddleware implements MiddlewareInterface
{
    public function __construct(private BackofficeAuth $auth)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $ctx = $this->auth->current();
        if ($ctx === null) {
            throw HttpException::unauthorized();
        }
        if (!$ctx->can(Permission::BACKOFFICE_ACCESS)) {
            throw HttpException::forbidden('Je account heeft geen toegang tot de back-office.');
        }

        return $next($request->withAttribute('auth', $ctx));
    }
}
