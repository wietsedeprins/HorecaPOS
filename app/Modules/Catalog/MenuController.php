<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;

/** Sprint 26: menu's, vertalingen en suggesties in Beheer → Catalogus. */
final class MenuController
{
    public function __construct(
        private MenuService $menus,
        private TranslationService $translations,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $ctx = $this->ctx($request);

        return JsonResponse::data(['menus' => $this->menus->adminList($ctx), 'suggestions' => (object) $this->menus->suggestions($ctx->organizationId)]);
    }

    public function create(Request $request): JsonResponse
    {
        return JsonResponse::data(['id' => $this->menus->save($this->ctx($request), null, $request->all())], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['id' => $this->menus->save($this->ctx($request), (int) $id, $request->all())]);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $this->menus->setArchived($this->ctx($request), (int) $id, true);

        return JsonResponse::data(['archived' => true]);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $this->menus->setArchived($this->ctx($request), (int) $id, false);

        return JsonResponse::data(['archived' => false]);
    }

    public function delete(Request $request, string $id): JsonResponse
    {
        $this->menus->delete($this->ctx($request), (int) $id);

        return JsonResponse::data(['deleted' => true]);
    }

    public function suggestions(Request $request, string $id): JsonResponse
    {
        $this->menus->saveSuggestions($this->ctx($request), (int) $id, $request->all());

        return JsonResponse::data(['saved' => true]);
    }

    public function translations(Request $request): JsonResponse
    {
        return JsonResponse::data(['items' => $this->translations->adminList($this->ctx($request))]);
    }

    public function saveTranslations(Request $request): JsonResponse
    {
        return JsonResponse::data(['saved' => $this->translations->save($this->ctx($request), $request->all())]);
    }

    private function ctx(Request $request): AuthContext
    {
        return $request->attribute('auth');
    }
}
