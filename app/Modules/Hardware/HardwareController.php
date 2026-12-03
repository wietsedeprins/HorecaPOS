<?php

declare(strict_types=1);

namespace App\Modules\Hardware;

use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;
use App\Modules\Auth\EmailTokens;
use App\Modules\Platform\PlatformAudit;
use App\Services\Mollie\MollieException;
use App\Services\Security\RateLimiter;

/** Sprint 16: hardware in Beheer, op de website (aanvragen) en in platformbeheer. */
final class HardwareController
{
    public function __construct(
        private HardwareService $hardware,
        private HardwareOrderService $orders,
        private RentalService $rentals,
        private HardwarePayments $payments,
        private PlatformAudit $platformAudit,
        private RateLimiter $limiter,
        private Config $config,
        private EmailTokens $links,
        private Database $db,
    ) {
    }

    // ---------------------------------------------------------------- publiek (geen sessie)

    public function catalog(Request $request): JsonResponse
    {
        $lang = in_array($request->query('lang'), ['nl', 'fr', 'en'], true) ? (string) $request->query('lang') : 'nl';

        return JsonResponse::data($this->hardware->catalog($lang));
    }

    public function image(Request $request, string $id): Response
    {
        $img = $this->hardware->image((int) $id) ?? throw HttpException::notFound();

        return new Response($img[0], 200, ['Content-Type' => $img[1], 'Cache-Control' => 'public, max-age=86400', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'"]);
    }

    public function request(Request $request): JsonResponse
    {
        return JsonResponse::data($this->hardware->request($request->all(), $this->ip($request)), 201);
    }

    /** Webhook van Mollie (id=tr_…): de status wordt zelf opgevraagd, de inhoud niet vertrouwd. */
    public function webhook(Request $request): JsonResponse
    {
        if ($this->limiter->hit('hw-webhook:' . $this->ip($request), 120, 60, 60)) {
            throw HttpException::tooManyAttempts(60);
        }
        $this->sync((string) ($request->all()['id'] ?? ''));

        return JsonResponse::data(['ok' => true]);
    }

    // ---------------------------------------------------------------- Beheer (vereniging)

    public function show(Request $request): JsonResponse
    {
        $ctx = $this->viewer($request);
        $org = $ctx->organizationId;
        // Terug van de betaalpagina: open betalingen meteen bijwerken (de webhook kan later komen).
        foreach ($this->db->query("(SELECT mollie_payment_id FROM POS_hw_orders WHERE organization_id = ? AND status = 'ordered' AND mollie_payment_id IS NOT NULL ORDER BY id DESC LIMIT 2)
                                   UNION ALL (SELECT mollie_payment_id FROM POS_hw_rentals WHERE organization_id = ? AND status = 'reserved' AND mollie_payment_id IS NOT NULL ORDER BY id DESC LIMIT 2)", [$org, $org])->fetchAll(\PDO::FETCH_COLUMN) as $pid) {
            $this->sync((string) $pid);
        }

        return JsonResponse::data($this->hardware->catalog('nl') + [
            'advice' => $this->hardware->advice($org),
            'orders' => $this->orders->forOrganization($org),
            'rentals' => $this->rentals->forOrganization($org),
            'can_order' => $ctx->can(Permission::ORGANIZATION_MANAGE),
        ]);
    }

    public function periods(Request $request): JsonResponse
    {
        $this->viewer($request);

        return JsonResponse::data(['periods' => $this->rentals->periods((int) ($request->query('bundle_id') ?? 0))]);
    }

    public function order(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);

        return JsonResponse::data($this->orders->place($ctx->organizationId, $ctx->userId, $request->all()), 201);
    }

    public function cancelOrder(Request $request, string $id): JsonResponse
    {
        $ctx = $this->owner($request);
        $this->orders->cancel($ctx->organizationId, (int) $id, $ctx->userId);

        return JsonResponse::data(['orders' => $this->orders->forOrganization($ctx->organizationId)]);
    }

    public function rent(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);

        return JsonResponse::data($this->rentals->book($ctx->organizationId, $ctx->userId, $request->all()), 201);
    }

    public function cancelRental(Request $request, string $id): JsonResponse
    {
        $ctx = $this->owner($request);
        $this->rentals->cancel($ctx->organizationId, (int) $id, $ctx->userId);

        return JsonResponse::data(['rentals' => $this->rentals->forOrganization($ctx->organizationId)]);
    }

    // ---------------------------------------------------------------- platformbeheer

    public function admin(Request $request): JsonResponse
    {
        return JsonResponse::data($this->hardware->admin() + ['orders' => $this->orders->all(), 'rentals' => $this->rentals->all()]);
    }

    public function saveProduct(Request $request, ?string $id = null): JsonResponse
    {
        $pid = $this->hardware->saveProduct($id !== null ? (int) $id : null, $request->all());
        $this->log($request, null, $id === null ? 'hardware.product_created' : 'hardware.product_updated', ['product_id' => $pid]);

        return JsonResponse::data(['id' => $pid] + $this->hardware->admin(), $id === null ? 201 : 200);
    }

    public function productImage(Request $request, string $id): JsonResponse
    {
        $image = $request->all()['image'] ?? null;
        $this->hardware->saveImage((int) $id, is_string($image) ? $image : null);
        $this->log($request, null, 'hardware.product_image', ['product_id' => (int) $id]);

        return JsonResponse::data($this->hardware->admin());
    }

    public function saveBundle(Request $request, ?string $id = null): JsonResponse
    {
        $bid = $this->hardware->saveBundle($id !== null ? (int) $id : null, $request->all());
        $this->log($request, null, $id === null ? 'hardware.bundle_created' : 'hardware.bundle_updated', ['bundle_id' => $bid]);

        return JsonResponse::data(['id' => $bid] + $this->hardware->admin(), $id === null ? 201 : 200);
    }

    public function saveUnit(Request $request, ?string $id = null): JsonResponse
    {
        $uid = $this->hardware->saveUnit($id !== null ? (int) $id : null, $request->all());
        $this->log($request, null, 'hardware.unit_saved', ['unit_id' => $uid]);

        return JsonResponse::data(['id' => $uid] + $this->hardware->admin(), $id === null ? 201 : 200);
    }

    public function handled(Request $request, string $id): JsonResponse
    {
        $this->hardware->handleRequest((int) $id);
        $this->log($request, null, 'hardware.request_handled', ['request_id' => (int) $id]);

        return JsonResponse::data($this->hardware->admin());
    }

    public function orderAction(Request $request, string $id, string $action): JsonResponse
    {
        $org = (int) ($this->db->query('SELECT organization_id FROM POS_hw_orders WHERE id = ?', [(int) $id])->fetchColumn() ?: throw HttpException::notFound());
        match ($action) {
            'ship' => $this->orders->ship((int) $id, is_string($t = $request->all()['tracking'] ?? null) && trim($t) !== '' ? mb_substr(trim($t), 0, 100) : null),
            'deliver' => $this->orders->deliver((int) $id),
            'cancel' => $this->orders->cancel($org, (int) $id, null),
        };
        $this->log($request, $org, 'hardware.order_' . $action, ['order_id' => (int) $id]);

        return JsonResponse::data(['orders' => $this->orders->all()]);
    }

    public function rentalAction(Request $request, string $id, string $action): JsonResponse
    {
        $org = (int) ($this->db->query('SELECT organization_id FROM POS_hw_rentals WHERE id = ?', [(int) $id])->fetchColumn() ?: throw HttpException::notFound());
        $data = $request->all();
        $extra = [];
        match ($action) {
            'out' => $extra = $this->rentals->out((int) $id, fn (string $path): string => $this->links->link($path)),
            'returned' => $this->rentals->returned((int) $id, $data),
            'close' => $this->rentals->close((int) $id, is_int($data['damage_cents'] ?? null) ? $data['damage_cents'] : 0, is_string($data['damage_note'] ?? null) ? mb_substr(trim($data['damage_note']), 0, 400) : null),
            'cancel' => $this->rentals->cancel($org, (int) $id, null, true),
        };
        $this->log($request, $org, 'hardware.rental_' . $action, ['rental_id' => (int) $id]);

        return JsonResponse::data($extra + ['rentals' => $this->rentals->all()]);
    }

    // ---------------------------------------------------------------- hulp

    /** Betaling bij Mollie opvragen en de juiste bestelling of huur bijwerken. */
    private function sync(string $paymentId): void
    {
        if (preg_match('/^tr_[A-Za-z0-9]{4,40}$/', $paymentId) !== 1) {
            return;
        }
        try {
            $p = $this->payments->payment($paymentId);
        } catch (MollieException) {
            return; // Mollie probeert het later opnieuw
        }
        $this->orders->paymentChanged($p);
        $this->rentals->paymentChanged($p);
    }

    /** Bekijken: wie toestellen of de organisatie beheert. */
    private function viewer(Request $request): AuthContext
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        if (!$ctx->can(Permission::ORGANIZATION_MANAGE) && !$ctx->can(Permission::DEVICES_MANAGE)) {
            throw HttpException::forbidden('Alleen wie toestellen beheert, ziet de hardware.');
        }

        return $ctx;
    }

    /** Kopen en huren: alleen de eigenaar (betaalt). */
    private function owner(Request $request): AuthContext
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        if (!$ctx->can(Permission::ORGANIZATION_MANAGE)) {
            throw HttpException::forbidden('Alleen de eigenaar kan hardware kopen of huren.');
        }

        return $ctx;
    }

    /** @param array<string, mixed> $details */
    private function log(Request $request, ?int $org, string $action, array $details): void
    {
        $this->platformAudit->record((int) $request->attribute('platform_user')['id'], $org, $action, $details);
    }

    private function ip(Request $request): string
    {
        return $request->ip((bool) $this->config->get('app.trust_proxy', false));
    }
}
