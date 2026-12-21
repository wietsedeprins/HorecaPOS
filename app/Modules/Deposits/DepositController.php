<?php

declare(strict_types=1);

namespace App\Modules\Deposits;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;

/**
 * Sprint 23: waarborgen. Kassa: teruggeven (payments.take). Beheer: saldo bekijken (reports.view),
 * afboeken (club.manage), leeggoed bij leveranciers (stock.manage; bekijken met reports.view).
 */
final class DepositController
{
    private const POS_TYPES = ['pos', 'tablet', 'handheld'];

    public function __construct(
        private DepositService $deposits,
        private SupplierEmptiesService $empties,
        private Authorizer $authorizer,
    ) {
    }

    // ---------------------------------------------------------------- kassa

    /** POST /api/v1/pos/deposits/returns {return_uuid, lines[{variant_id, quantity}], member_id?} */
    public function giveBack(Request $request): JsonResponse
    {
        $device = $request->attribute('device');
        if (!in_array($device['type'], self::POS_TYPES, true)) {
            throw HttpException::forbidden('Waarborgen teruggeven kan alleen op een kassa, tablet of handheld.');
        }
        $out = $this->deposits->giveBack($device, $request->attribute('staff'), $request->all());

        return JsonResponse::data($out, $out['replayed'] ? 200 : 201);
    }

    // ---------------------------------------------------------------- beheer

    public function index(Request $request): JsonResponse
    {
        [$org, $loc] = $this->location($request, Permission::REPORTS_VIEW);
        $in = new Input(['event_id' => $request->query('event_id')]);
        $eventId = $in->int('event_id', false, 1);
        $in->validate();

        return JsonResponse::data($this->deposits->overview($org, $loc, $eventId));
    }

    public function writeOff(Request $request): JsonResponse
    {
        [$org, $loc, $userId] = $this->location($request, Permission::CLUB_MANAGE);

        return JsonResponse::data($this->deposits->writeOff($org, $loc, $userId, $request->all()), 201);
    }

    public function empties(Request $request): JsonResponse
    {
        [$org, $loc] = $this->location($request, Permission::REPORTS_VIEW, Permission::STOCK_MANAGE);

        return JsonResponse::data($this->empties->overview($org, $loc) + ['suppliers' => $this->empties->suppliers($org), 'variants' => $this->empties->depositVariants($org)]);
    }

    public function emptiesMove(Request $request): JsonResponse
    {
        [$org, $loc, $userId] = $this->location($request, Permission::STOCK_MANAGE);

        return JsonResponse::data($this->empties->move($org, $loc, $userId, $request->all()) + ['suppliers' => $this->empties->suppliers($org), 'variants' => $this->empties->depositVariants($org)], 201);
    }

    public function supplierCreate(Request $request): JsonResponse
    {
        $ctx = $this->org($request);

        return JsonResponse::data(['id' => $this->empties->saveSupplier($ctx->organizationId, $ctx->userId, null, $request->all()), 'suppliers' => $this->empties->suppliers($ctx->organizationId)], 201);
    }

    public function supplierUpdate(Request $request, string $id): JsonResponse
    {
        $ctx = $this->org($request);
        $this->empties->saveSupplier($ctx->organizationId, $ctx->userId, (int) $id, $request->all());

        return JsonResponse::data(['suppliers' => $this->empties->suppliers($ctx->organizationId)]);
    }

    /** @return array{0: int, 1: int, 2: int} organisatie, vestiging, gebruiker */
    private function location(Request $request, string $permission, ?string $alternative = null): array
    {
        $in = new Input(['location_id' => $request->query('location_id') ?? ($request->all()['location_id'] ?? null)]);
        $loc = (int) $in->int('location_id', true, 1);
        $in->validate();
        $ctx = $request->attribute('auth');
        if ($alternative === null || !$ctx->can($alternative, $loc)) {
            $this->authorizer->require($ctx, $permission, $loc);
        }

        return [$ctx->organizationId, $loc, $ctx->userId];
    }

    private function org(Request $request): \App\Modules\Access\AuthContext
    {
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::STOCK_MANAGE);

        return $ctx;
    }
}
