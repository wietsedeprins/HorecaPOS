<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;

/**
 * Sprint 21A: POST /api/v1/pos/offline — de wachtrij van een kassa die zonder internet werkte.
 *
 * Vraagt een aangemelde medewerker (PIN) op dit toestel, zoals elke andere kassa-actie: wie een
 * toestelcookie heeft maar geen PIN kent, kan zo niets op naam van een ander boeken.
 */
final class OfflineController
{
    private const POS_TYPES = ['pos', 'tablet', 'handheld'];

    public function __construct(private OfflineSyncService $sync)
    {
    }

    public function sync(Request $request): JsonResponse
    {
        $device = $request->attribute('device');
        if (!in_array($device['type'], self::POS_TYPES, true)) {
            throw HttpException::forbidden('Dit toestel is geen kassa.');
        }

        return JsonResponse::data($this->sync->sync($device, $request->all()));
    }
}
