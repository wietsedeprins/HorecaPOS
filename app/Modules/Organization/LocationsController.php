<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;

final class LocationsController
{
    public function __construct(private OrganizationRepository $organizations)
    {
    }

    /** GET /api/v1/locations — vestigingen waar de gebruiker een rol heeft. */
    public function index(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');

        return JsonResponse::data(['locations' => $this->organizations->locations($ctx->organizationId, array_keys($ctx->locations))]);
    }
}
