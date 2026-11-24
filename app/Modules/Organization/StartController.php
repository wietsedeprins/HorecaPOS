<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;

/** GET /api/v1/start?location_id=: startcontrole (alleen lezen). Eigenaar of wie rapporten mag zien. */
final class StartController
{
    public function __construct(
        private StartCheck $check,
        private OrganizationSettings $settings,
        private Config $config,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        $in = new Input(['location_id' => $request->query('location_id')]);
        $loc = (int) $in->int('location_id', true, 1);
        $in->validate();
        if (!$ctx->can(Permission::ORGANIZATION_MANAGE, $loc) && !$ctx->can(Permission::REPORTS_VIEW, $loc)) {
            throw HttpException::forbidden('Je hebt geen toegang tot de startcontrole.');
        }

        return JsonResponse::data([
            'settings' => $this->settings->get($ctx->organizationId),
            'can_edit_settings' => $ctx->can(Permission::ORGANIZATION_MANAGE),
            'items' => $this->check->run($ctx->organizationId, $loc, $request->isSecure((bool) $this->config->get('app.trust_proxy', false))),
        ]);
    }
}
