<?php

declare(strict_types=1);

namespace App\Modules\Billing;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;
use App\Services\Mollie\MollieException;
use App\Services\Security\RateLimiter;

/** Abonnement (Sprint 10). Bekijken en wijzigen: alleen de eigenaar (organization.manage). */
final class BillingController
{
    public function __construct(
        private SubscriptionService $subscriptions,
        private RateLimiter $limiter,
        private Config $config,
    ) {
    }

    public function show(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);
        $this->subscriptions->refreshOpen($ctx->organizationId);

        return JsonResponse::data($this->subscriptions->view($ctx->organizationId));
    }

    public function start(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);

        return JsonResponse::data($this->subscriptions->start($ctx->organizationId, $ctx->userId));
    }

    public function cancel(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);
        if (($request->all()['confirm'] ?? null) !== 'OPZEGGEN') {
            throw HttpException::conflict('confirm_required', 'Typ OPZEGGEN om te bevestigen.');
        }
        $this->subscriptions->cancel($ctx->organizationId, $ctx->userId);

        return JsonResponse::data($this->subscriptions->view($ctx->organizationId));
    }

    /** Webhook van Mollie (formulier id=tr_…). De inhoud wordt niet vertrouwd: de server vraagt de status zelf op. */
    public function webhook(Request $request): JsonResponse
    {
        if ($this->limiter->hit('billing-webhook:' . $request->ip((bool) $this->config->get('app.trust_proxy', false)), 120, 60, 60)) {
            throw HttpException::tooManyAttempts(60);
        }
        try {
            $this->subscriptions->handlePayment((string) ($request->all()['id'] ?? ''));
        } catch (MollieException) {
            // Mollie probeert het later opnieuw.
        }

        return JsonResponse::data(['ok' => true]);
    }

    private function owner(Request $request): AuthContext
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        if (!$ctx->can(Permission::ORGANIZATION_MANAGE)) {
            throw HttpException::forbidden('Alleen de eigenaar beheert het abonnement.');
        }

        return $ctx;
    }
}
