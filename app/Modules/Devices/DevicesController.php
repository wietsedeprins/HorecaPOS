<?php

declare(strict_types=1);

namespace App\Modules\Devices;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;

/** Toestelbeheer vanuit de back-office. */
final class DevicesController
{
    public function __construct(private DeviceAdminService $devices)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return JsonResponse::data(['devices' => $this->devices->list($request->attribute('auth'), $request->query('archived') === '1'), 'types' => DeviceRepository::TYPES]);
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
