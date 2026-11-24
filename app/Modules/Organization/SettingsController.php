<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;

/** GET/PUT /api/v1/organization/settings: btw-regime en naam op het ticket. Wijzigen: organization.manage. */
final class SettingsController
{
    public function __construct(private OrganizationSettings $settings, private Features $features)
    {
    }

    /** Sprint 13 (R1): functies aan/uit. Bekijken: iedereen in Beheer; wijzigen: de eigenaar. */
    public function features(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');

        return JsonResponse::data(['features' => $this->features->get($ctx->organizationId), 'can_manage' => $ctx->can(\App\Modules\Access\Permission::ORGANIZATION_MANAGE)]);
    }

    public function saveFeatures(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        if (!$ctx->can(\App\Modules\Access\Permission::ORGANIZATION_MANAGE)) {
            throw \App\Core\Http\HttpException::forbidden('Alleen de eigenaar zet functies aan of uit.');
        }

        return JsonResponse::data(['features' => $this->features->save($ctx->organizationId, (int) $ctx->userId, $request->all())]);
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
