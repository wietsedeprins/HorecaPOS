<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Session\SessionManager;

/**
 * CSRF-bescherming voor state-wijzigende verzoeken binnen een sessie.
 *
 * Het token wordt verwacht in het formulierveld "_token" of de header "X-CSRF-Token".
 * Bedoeld voor routes die op sessie-cookies steunen (webinterface én API vanuit de eigen frontend).
 */
final class CsrfMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private SessionManager $session)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        if (!in_array($request->method(), self::SAFE_METHODS, true)) {
            $token = (string) ($request->header('x-csrf-token') ?? $request->input('_token', ''));
            if (!$this->session->validateCsrfToken($token)) {
                throw new HttpException(419, 'csrf_token_mismatch', 'Ongeldig of verlopen beveiligingstoken. Vernieuw de pagina.');
            }
        }

        return $next($request);
    }
}
