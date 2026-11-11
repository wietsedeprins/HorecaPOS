<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Session\SessionManager;

/**
 * Start de sessie alleen voor routes die ze nodig hebben (niet voor de healthcheck of stateless API).
 */
final class StartSessionMiddleware implements MiddlewareInterface
{
    public function __construct(private SessionManager $session)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $this->session->start($request);

        return $next($request);
    }
}
