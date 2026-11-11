<?php

declare(strict_types=1);

namespace App\Modules\Access;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;

final class RolesController
{
    public function __construct(private RoleService $roles)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return JsonResponse::data($this->roles->list($request->attribute('auth')));
    }

    public function store(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $code = $in->string('code', true, 32);
        $name = $in->string('name', true, 64);
        $permissions = self::permissions($in);
        $in->validate();

        $id = $this->roles->create($request->attribute('auth'), (string) $code, (string) $name, $permissions);

        return JsonResponse::data(['id' => $id], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $in = new Input($request->all());
        $name = $in->string('name', true, 64);
        $permissions = self::permissions($in);
        $in->validate();

        $this->roles->update($request->attribute('auth'), (int) $id, (string) $name, $permissions);

        return JsonResponse::data(['updated' => true]);
    }

    /** @return list<string> */
    private static function permissions(Input $in): array
    {
        $list = $in->list('permissions', true, 100) ?? [];
        foreach ($list as $value) {
            if (!is_string($value)) {
                $in->addError('permissions', 'Lijst van rechtcodes verwacht.');
                return [];
            }
        }

        return $list;
    }
}
