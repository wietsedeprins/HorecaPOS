<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Auth\DeviceAuth;
use App\Modules\Billing\SubscriptionService;

/**
 * Vereist een gekoppeld, actief toestel (token-cookie). Zet request-attribuut "device".
 */
final class RequireDeviceMiddleware implements MiddlewareInterface
{
    public function __construct(private DeviceAuth $devices, private SubscriptionService $subscriptions)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $device = $this->devices->current($request);
        if ($device === null) {
            throw new HttpException(401, 'device_not_paired', 'Dit toestel is niet (meer) gekoppeld.');
        }

        // Sprint 10: abonnement verlopen of opgezegd → de kassa kan niets meer wijzigen (alleen lezen).
        if (!in_array($request->method(), ['GET', 'HEAD'], true) && str_starts_with($request->path(), '/api/v1/pos/')
            && !$this->subscriptions->canWrite((int) $device['organization_id'])) {
            throw new HttpException(402, 'subscription_inactive', 'Het abonnement van deze vereniging is niet actief. De kassa kan alleen nog lezen; de eigenaar kan het in Beheer → Instellingen → Abonnement in orde brengen.');
        }

        return $next($request->withAttribute('device', $device));
    }
}
