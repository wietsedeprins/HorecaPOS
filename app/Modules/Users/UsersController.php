<?php

declare(strict_types=1);

namespace App\Modules\Users;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\ValidationException;
use App\Modules\Access\AuthContext;

final class UsersController
{
    public function __construct(
        private UserService $users,
        private \App\Modules\Auth\MfaService $mfa,
        private \App\Modules\Auth\StaffAuth $staff,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        return JsonResponse::data(['users' => $this->users->list($this->ctx($request), $request->query('archived') === '1')]);
    }

    public function store(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $data = [
            'display_name' => (string) $in->string('display_name', true, 50),
            'full_name' => $in->string('full_name', false, 150),
            'email' => $in->email('email'),
            'password' => $in->secret('password'),
            'pin' => $in->secret('pin', false, 6),
            'roles' => self::roles($in, false),
        ];
        $in->validate();

        $id = $this->users->create($this->ctx($request), $data);

        return JsonResponse::data(['id' => $id], 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $in = new Input($request->all());
        $displayName = $in->string('display_name', true, 50);
        $fullName = $in->string('full_name', false, 150);
        $email = $in->email('email');
        $in->validate();

        $this->users->updateProfile($this->ctx($request), (int) $id, (string) $displayName, $fullName, $email);

        return JsonResponse::data(['updated' => true]);
    }

    public function setPassword(Request $request, string $id): JsonResponse
    {
        $in = new Input($request->all());
        $password = $in->secret('password');
        $in->validate();
        $this->users->setPassword($this->ctx($request), (int) $id, $password);

        return JsonResponse::data(['updated' => true]);
    }

    public function setPin(Request $request, string $id): JsonResponse
    {
        $in = new Input($request->all());
        $pin = $in->secret('pin', false, 6);
        $in->validate();
        $this->users->setPin($this->ctx($request), (int) $id, $pin);

        return JsonResponse::data(['updated' => true]);
    }

    /** Sprint 9 (B4): geldig tot en met een dag (JJJJ-MM-DD), of null = onbeperkt. */
    public function setValidUntil(Request $request, string $id): JsonResponse
    {
        $in = new Input($request->all());
        $date = $in->string('valid_until', false, 10);
        $in->validate();

        return JsonResponse::data(['valid_until' => $this->users->setValidUntil($this->ctx($request), (int) $id, $date !== '' ? $date : null)]);
    }

    public function setRoles(Request $request, string $id): JsonResponse
    {
        $in = new Input($request->all());
        $roles = self::roles($in, true);
        $in->validate();
        $this->users->setRoles($this->ctx($request), (int) $id, $roles);

        return JsonResponse::data(['updated' => true]);
    }

    public function disable(Request $request, string $id): JsonResponse
    {
        $this->users->disable($this->ctx($request), (int) $id);

        return JsonResponse::data(['status' => 'disabled']);
    }

    public function enable(Request $request, string $id): JsonResponse
    {
        $this->users->enable($this->ctx($request), (int) $id);

        return JsonResponse::data(['status' => 'active']);
    }

    public function resetMfa(Request $request, string $id): JsonResponse
    {
        $this->mfa->reset($this->ctx($request), (int) $id);

        return JsonResponse::data(['mfa' => 'reset']);
    }

    /** Sprint 13: verwijderen (echt wissen of verbergen) en terughalen. */
    public function remove(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['result' => $this->users->remove($this->ctx($request), (int) $id)]);
    }

    /** Sprint 18: POST /api/v1/users/{id}/pin-unlock */
    public function unlockPin(Request $request, string $id): JsonResponse
    {
        $this->users->unlockPin($this->ctx($request), (int) $id, $this->staff);

        return JsonResponse::data(['unlocked' => true]);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $this->users->restore($this->ctx($request), (int) $id);

        return JsonResponse::data(['result' => 'restored']);
    }

    public function anonymize(Request $request, string $id): JsonResponse
    {
        $this->users->anonymize($this->ctx($request), (int) $id);

        return JsonResponse::data(['status' => 'anonymized']);
    }

    /** @return list<array{location_id: int, role_id: int}> */
    private static function roles(Input $in, bool $required): array
    {
        $list = $in->list('roles', $required, 50) ?? [];
        $roles = [];
        foreach ($list as $i => $entry) {
            $entryInput = new Input(is_array($entry) ? $entry : []);
            $locationId = $entryInput->int('location_id', true, 1);
            $roleId = $entryInput->int('role_id', true, 1);
            try {
                $entryInput->validate();
            } catch (ValidationException $e) {
                foreach ($e->errors() as $field => $message) {
                    $in->addError("roles.$i.$field", $message);
                }
                continue;
            }
            $roles[] = ['location_id' => (int) $locationId, 'role_id' => (int) $roleId];
        }

        return $roles;
    }

    private function ctx(Request $request): AuthContext
    {
        return $request->attribute('auth');
    }
}
