<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;

/** Sprint 17: vestigingen beheren (Beheer → Instellingen → Vestigingen, alleen de eigenaar). */
final class LocationAdminController
{
    public function __construct(private LocationService $locations)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return JsonResponse::data($this->locations->overview($this->ctx($request)));
    }

    public function create(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);
        $id = $this->locations->create($ctx, $request->all());

        return JsonResponse::data(['id' => $id] + $this->locations->overview($ctx), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $ctx = $this->ctx($request);
        $this->locations->update($ctx, (int) $id, $request->all());

        return JsonResponse::data($this->locations->overview($ctx));
    }

    public function action(Request $request, string $id, string $action): JsonResponse
    {
        $ctx = $this->ctx($request);
        match ($action) {
            'close' => $this->locations->close($ctx, (int) $id, $request->all()),
            'reopen' => $this->locations->reopen($ctx, (int) $id, $request->all()),
            'delete' => $this->locations->delete($ctx, (int) $id),
        };

        return JsonResponse::data($this->locations->overview($ctx));
    }

    private function ctx(Request $request): AuthContext
    {
        return $request->attribute('auth');
    }
}
