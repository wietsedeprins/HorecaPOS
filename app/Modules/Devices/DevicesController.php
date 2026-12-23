<?php

declare(strict_types=1);

namespace App\Modules\Devices;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;

/** Toestelbeheer vanuit de back-office. */
final class DevicesController
{
    public function __construct(private DeviceAdminService $devices, private \App\Modules\Billing\SubscriptionService $subscriptions)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $request->attribute('auth');

        return JsonResponse::data(['devices' => $this->devices->list($ctx, $request->query('archived') === '1'), 'types' => DeviceRepository::TYPES,
            'kiosk' => $this->subscriptions->kioskView($ctx->organizationId)]);
    }

    /** Sprint 25: kiosk tijdelijk sluiten of het maximumbedrag wijzigen. */
    public function kiosk(Request $request, string $id): JsonResponse
    {
        $this->devices->updateKiosk($request->attribute('auth'), (int) $id, $request->all());

        return JsonResponse::data(['result' => 'saved']);
    }

    public function store(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $locationId = $in->int('location_id', true, 1);
        $name = $in->string('name', true, 64);
        $type = $in->oneOf('type', DeviceRepository::TYPES, true);
        $in->validate();

        return JsonResponse::data($this->devices->create($request->attribute('auth'), (int) $locationId, (string) $name, (string) $type), 201);
    }

    public function pairingCode(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data($this->devices->newPairingCode($request->attribute('auth'), (int) $id));
    }

    /** Sprint 13: verwijderen (echt wissen of verbergen) en terughalen. */
    public function remove(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['result' => $this->devices->remove($request->attribute('auth'), (int) $id)]);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $this->devices->restore($request->attribute('auth'), (int) $id);

        return JsonResponse::data(['result' => 'restored']);
    }

    public function revoke(Request $request, string $id): JsonResponse
    {
        $this->devices->revoke($request->attribute('auth'), (int) $id);

        return JsonResponse::data(['status' => 'revoked']);
    }
}
