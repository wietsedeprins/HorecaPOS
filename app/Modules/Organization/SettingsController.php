<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;

/** GET/PUT /api/v1/organization/settings: btw-regime en naam op het ticket. Wijzigen: organization.manage. */
final class SettingsController
{
    public function __construct(private OrganizationSettings $settings)
    {
    }

    public function show(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');

        return JsonResponse::data($this->settings->get($ctx->organizationId));
    }

    public function update(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');

        return JsonResponse::data($this->settings->update($ctx, $request->all()));
    }
}
