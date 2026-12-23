<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Access\AuthContext;
use App\Modules\Auth\StaffAuth;

final class CatalogController
{
    public function __construct(
        private CatalogService $catalog,
        private CsvImporter $importer,
        private DeviceCatalog $deviceCatalog,
        private StaffAuth $staff,
        private ProductImages $images,
    ) {
    }

    // ---- beheer

    public function admin(Request $request): JsonResponse
    {
        return JsonResponse::data($this->catalog->adminView($this->ctx($request)));
    }

    public function createArea(Request $request): JsonResponse
    {
        return JsonResponse::data(['id' => $this->catalog->saveArea($this->ctx($request), null, $request->all())], 201);
    }

    public function updateArea(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['id' => $this->catalog->saveArea($this->ctx($request), (int) $id, $request->all())]);
    }

    public function createCategory(Request $request): JsonResponse
    {
        return JsonResponse::data(['id' => $this->catalog->saveCategory($this->ctx($request), null, $request->all())], 201);
    }

    public function updateCategory(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['id' => $this->catalog->saveCategory($this->ctx($request), (int) $id, $request->all())]);
    }

    public function createProduct(Request $request): JsonResponse
    {
        return JsonResponse::data(['id' => $this->catalog->saveProduct($this->ctx($request), null, $request->all())], 201);
    }

    public function updateProduct(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['id' => $this->catalog->saveProduct($this->ctx($request), (int) $id, $request->all())]);
    }

    /** Sprint 13: verwijderen (echt wissen of verbergen) en terughalen. */
    public function remove(Request $request, string $kind, string $id): JsonResponse
    {
        return JsonResponse::data(['result' => $this->catalog->remove($this->ctx($request), self::kind($kind), (int) $id)]);
    }

    public function restore(Request $request, string $kind, string $id): JsonResponse
    {
        $this->catalog->restore($this->ctx($request), self::kind($kind), (int) $id);

        return JsonResponse::data(['result' => 'restored']);
    }

    private static function kind(string $segment): string
    {
        return ['products' => 'product', 'categories' => 'category', 'modifier-groups' => 'modifier-group', 'areas' => 'area'][$segment];
    }

    public function archiveProduct(Request $request, string $id): JsonResponse
    {
        $this->catalog->setProductStatus($this->ctx($request), (int) $id, 'archived');

        return JsonResponse::data(['status' => 'archived']);
    }

    public function restoreProduct(Request $request, string $id): JsonResponse
    {
        $this->catalog->setProductStatus($this->ctx($request), (int) $id, 'active');

        return JsonResponse::data(['status' => 'active']);
    }

    public function createModifierGroup(Request $request): JsonResponse
    {
        return JsonResponse::data(['id' => $this->catalog->saveModifierGroup($this->ctx($request), null, $request->all())], 201);
    }

    public function updateModifierGroup(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['id' => $this->catalog->saveModifierGroup($this->ctx($request), (int) $id, $request->all())]);
    }

    public function locationSetting(Request $request, string $variantId, string $locationId): JsonResponse
    {
        $this->catalog->saveLocationSetting($this->ctx($request), (int) $variantId, (int) $locationId, $request->all());

        return JsonResponse::data(['updated' => true]);
    }

    public function import(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $csv = $in->secret('csv', true, CsvImporter::MAX_BYTES);
        $in->validate();
        $dryRun = ($request->input('dry_run', true)) !== false;

        return JsonResponse::data($this->importer->run($this->ctx($request), (string) $csv, $dryRun));
    }

    // ---- toestel

    /** GET /api/v1/catalog — met ETag; 304 als er niets veranderd is. */
    public function device(Request $request): Response
    {
        $device = $request->attribute('device');
        $etag = $this->deviceCatalog->etag($device['organization_id'], $device['location_id']);
        if ($request->header('if-none-match') === $etag) {
            $response = new Response('', 304);
        } else {
            $response = JsonResponse::data($this->deviceCatalog->build($device['organization_id'], $device['location_id']));
        }
        $response->setHeader('ETag', $etag);
        $response->setHeader('Cache-Control', 'private, no-cache');

        return $response;
    }

    /** POST /api/v1/device/catalog/variants/{id}/availability */
    public function deviceAvailability(Request $request, string $variantId): JsonResponse
    {
        $device = $request->attribute('device');
        $staff = $this->staff->current($request, $device);
        if ($staff === null) {
            throw new HttpException(401, 'staff_locked', 'Meld je eerst aan met je PIN.');
        }
        $in = new Input($request->all());
        $available = $request->input('is_available');
        if (!is_bool($available)) {
            $in->addError('is_available', 'Moet true of false zijn.');
        }
        $in->validate();
        $this->catalog->setAvailabilityFromDevice($device, $staff, (int) $variantId, $available);

        return JsonResponse::data(['is_available' => $available]);
    }

    /** Sprint 25: foto van een product opladen (base64) of wissen (leeg). */
    public function productImage(Request $request, string $id): JsonResponse
    {
        $image = $request->all()['image'] ?? null;

        return JsonResponse::data(['image_version' => $this->images->save($this->ctx($request), (int) $id, is_string($image) ? $image : null)]);
    }

    /** Foto voor Beheer (sessie) of voor een toestel van dezelfde organisatie. */
    public function productImageFile(Request $request, string $id): Response
    {
        $device = $request->attribute('device');
        $org = is_array($device) ? (int) $device['organization_id'] : $this->ctx($request)->organizationId;
        $img = $this->images->get((int) $org, (int) $id) ?? throw HttpException::notFound();
        $cache = $request->query('v') === $img[2] ? 'private, max-age=604800, immutable' : 'private, no-cache';

        return new Response($img[0], 200, ['Content-Type' => $img[1], 'Cache-Control' => $cache, 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'"]);
    }

    private function ctx(Request $request): AuthContext
    {
        return $request->attribute('auth');
    }
}
