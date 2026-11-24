<?php

declare(strict_types=1);

namespace App\Modules\Floor;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;

final class FloorController
{
    public function __construct(
        private FloorService $floor,
        private FloorRepository $repository,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $in = new Input(['location_id' => $request->query('location_id')]);
        $locationId = $in->int('location_id', true, 1);
        $in->validate();

        return JsonResponse::data($this->floor->view($request->attribute('auth'), (int) $locationId));
    }

    public function createArea(Request $request): JsonResponse
    {
        return JsonResponse::data(['id' => $this->floor->saveArea($request->attribute('auth'), null, $request->all())], 201);
    }

    public function updateArea(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['id' => $this->floor->saveArea($request->attribute('auth'), (int) $id, $request->all())]);
    }

    public function createTable(Request $request): JsonResponse
    {
        return JsonResponse::data(['id' => $this->floor->saveTable($request->attribute('auth'), null, $request->all())], 201);
    }

    public function updateTable(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['id' => $this->floor->saveTable($request->attribute('auth'), (int) $id, $request->all())]);
    }

    public function bulkTables(Request $request): JsonResponse
    {
        return JsonResponse::data($this->floor->bulkTables($request->attribute('auth'), $request->all()), 201);
    }

    public function locationSettings(Request $request, string $id): JsonResponse
    {
        $this->floor->saveLocationSettings($request->attribute('auth'), (int) $id, $request->all());

        return JsonResponse::data(['updated' => true]);
    }

    public function deviceAreas(Request $request, string $id): JsonResponse
    {
        $ctx = $request->attribute('auth');
        if ($this->repository->findDevice($ctx->organizationId, (int) $id) === null) {
            throw \App\Core\Http\HttpException::notFound();
        }
        if ($request->method() === 'PUT') {
            $in = new Input($request->all());
            $ids = $in->list('area_ids', true, 50) ?? [];
            $in->validate();
            $this->floor->setDeviceAreas($ctx, (int) $id, $ids);
        }

        return JsonResponse::data([
            'area_ids' => $this->repository->deviceAreas($ctx->organizationId, (int) $id),
            'areas' => $this->repository->productionAreas($ctx->organizationId),
        ]);
    }
}
