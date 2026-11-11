<?php

declare(strict_types=1);

namespace App\Modules\Audit;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;

final class AuditController
{
    public function __construct(
        private AuditRepository $audit,
        private Authorizer $authz,
    ) {
    }

    /** GET /api/v1/audit?before_id=&limit= */
    public function index(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        $this->authz->require($ctx, Permission::AUDIT_VIEW);
        $in = new Input(['before_id' => $request->query('before_id'), 'limit' => $request->query('limit')]);
        $beforeId = $in->int('before_id', false, 1);
        $limit = $in->int('limit', false, 1, 200) ?? 50;
        $in->validate();

        $entries = $this->audit->list($ctx->organizationId, $ctx->locationsWith(Permission::AUDIT_VIEW), $beforeId, $limit);

        return JsonResponse::data(['entries' => $entries, 'next_before_id' => count($entries) === $limit ? end($entries)['id'] : null]);
    }
}
