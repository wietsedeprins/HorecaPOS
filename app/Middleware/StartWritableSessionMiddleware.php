<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Session\SessionManager;

/**
 * Voor routes die de sessie wijzigen (login, logout, PIN, CSRF-token ophalen).
 * De sessie blijft open tot de response klaar is en wordt dan weggeschreven.
 */
final class StartWritableSessionMiddleware implements MiddlewareInterface
{
    public function __construct(private SessionManager $session)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $this->session->start($request, true);
        try {
            return $next($request);
        } finally {
            $this->session->close();
        }
    }
}
