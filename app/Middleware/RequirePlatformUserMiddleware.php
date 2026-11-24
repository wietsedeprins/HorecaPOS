<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Platform\PlatformAuth;

/** Vereist een aangemelde platformbeheerder (met tweestapsverificatie). Zet "platform_user". */
final class RequirePlatformUserMiddleware implements MiddlewareInterface
{
    public function __construct(private PlatformAuth $auth)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $user = $this->auth->current();
        if ($user === null) {
            throw HttpException::unauthorized();
        }

        return $next($request->withAttribute('platform_user', $user));
    }
}
