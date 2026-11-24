<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\Permission;
use App\Modules\Auth\BackofficeAuth;
use App\Modules\Billing\SubscriptionService;

/**
 * Vereist een aangemelde back-office-gebruiker met backoffice.access.
 * Zet het AuthContext-object als request-attribuut "auth".
 */
final class RequireBackofficeUserMiddleware implements MiddlewareInterface
{
    /** Sprint 10: wat ook zonder actief abonnement moet kunnen (in orde brengen, account, export, ondersteuning). */
    private const ALWAYS_ALLOWED = ['/api/v1/billing', '/api/v1/auth/', '/api/v1/organization/export', '/api/v1/support', '/api/v1/archive'];

    public function __construct(private BackofficeAuth $auth, private SubscriptionService $subscriptions)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $ctx = $this->auth->current();
        if ($ctx === null) {
            $pending = $this->auth->pending();
            if ($pending !== null) {
                throw new HttpException(401, $pending['purpose'] === 'enroll' ? 'mfa_enrollment_required' : 'mfa_required', 'Rond eerst de tweestapsverificatie af.');
            }
            throw HttpException::unauthorized();
        }
        if (!$ctx->can(Permission::BACKOFFICE_ACCESS)) {
            throw HttpException::forbidden('Je account heeft geen toegang tot de back-office.');
        }

        if (!in_array($request->method(), ['GET', 'HEAD'], true) && !$this->allowed($request->path()) && !$this->subscriptions->canWrite($ctx->organizationId)) {
            throw new HttpException(402, 'subscription_inactive', 'Het abonnement is niet actief: je kunt alles bekijken en exporteren, maar niets wijzigen. Breng het in orde in Beheer → Instellingen → Abonnement.');
        }

        return $next($request->withAttribute('auth', $ctx));
    }

    private function allowed(string $path): bool
    {
        foreach (self::ALWAYS_ALLOWED as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
