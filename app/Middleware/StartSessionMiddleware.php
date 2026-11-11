<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Session\SessionManager;

/**
 * Laadt de sessie read-only en sluit ze meteen (geen sessielock tijdens het request).
 * Voor de meeste API-routes volstaat dit.
 */
final class StartSessionMiddleware implements MiddlewareInterface
{
    public function __construct(private SessionManager $session)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $this->session->start($request, false);

        return $next($request);
    }
}
