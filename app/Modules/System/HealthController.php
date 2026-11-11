<?php

declare(strict_types=1);

namespace App\Modules\System;

use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Services\Health\HealthService;

/**
 * GET /api/health
 *
 * Bewust minimaal: geen versie, geen hostnamen, geen paden, geen foutboodschappen.
 * Geschikt voor uptime-monitoring en voor apparaten (tablets, KDS) om connectiviteit te testen.
 */
final class HealthController
{
    public function __construct(private HealthService $health)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $result = $this->health->run();

        return new JsonResponse(
            [
                'status' => $result['healthy'] ? 'ok' : 'degraded',
                'checks' => $result['checks'],
                'time' => gmdate('Y-m-d\TH:i:s\Z'),
            ],
            $result['healthy'] ? 200 : 503,
        );
    }
}
