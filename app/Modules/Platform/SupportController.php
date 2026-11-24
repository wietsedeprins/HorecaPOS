<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;

/** Kant van de vereniging: tijdelijke toegang voor ondersteuning geven of intrekken (eigenaar). */
final class SupportController
{
    public function __construct(private SupportGrants $grants)
    {
    }

    public function show(Request $request): JsonResponse
    {
        return JsonResponse::data(['grant' => $this->grants->active($this->owner($request)->organizationId), 'hours' => SupportGrants::HOURS]);
    }

    public function grant(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);
        $in = new Input($request->all());
        $reason = $in->string('reason', false, 200);
        $in->validate();

        return JsonResponse::data(['grant' => $this->grants->grant($ctx->organizationId, $ctx->userId, $reason !== null && trim($reason) !== '' ? trim($reason) : null)], 201);
    }

    public function revoke(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);
        $this->grants->revoke($ctx->organizationId, $ctx->userId);

        return JsonResponse::data(['grant' => null]);
    }

    private function owner(Request $request): AuthContext
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        if (!$ctx->can(Permission::ORGANIZATION_MANAGE)) {
            throw HttpException::forbidden('Alleen de eigenaar beslist over toegang voor ondersteuning.');
        }

        return $ctx;
    }
}
