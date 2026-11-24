<?php

declare(strict_types=1);

namespace App\Modules\Platform;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Session\SessionManager;

/** Platformbeheer (Sprint 10). */
final class PlatformController
{
    public function __construct(private PlatformAuth $auth, private PlatformService $platform, private SessionManager $session)
    {
    }

    public function login(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $email = (string) $in->string('email', true, 190);
        $password = (string) $in->secret('password', true, 200);
        $in->validate();

        return JsonResponse::data(['next' => $this->auth->login($request, $email, $password), 'csrf_token' => $this->session->csrfToken()]);
    }

    public function enroll(Request $request): JsonResponse
    {
        return JsonResponse::data($this->auth->startEnrollment());
    }

    public function verify(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $code = (string) $in->string('code', true, 12);
        $in->validate();
        $this->auth->verify($code);

        return JsonResponse::data(['user' => $this->auth->current(), 'csrf_token' => $this->session->csrfToken()]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout();

        return JsonResponse::data(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        return JsonResponse::data(['user' => $request->attribute('platform_user')]);
    }

    public function organizations(Request $request): JsonResponse
    {
        return JsonResponse::data(['organizations' => $this->platform->organizations()]);
    }

    public function act(Request $request, string $id, string $action): JsonResponse
    {
        $this->platform->act((int) $request->attribute('platform_user')['id'], (int) $id, $action, $request->all());

        return JsonResponse::data(['organizations' => $this->platform->organizations()]);
    }

    /** Definitief verwijderen: alleen na opzegging en bewaartermijn (of een lang verlopen, nooit betaalde proef). */
    public function delete(Request $request, string $id): JsonResponse
    {
        $this->platform->delete((int) $request->attribute('platform_user')['id'], (int) $id, (string) ($request->all()['confirm'] ?? ''));

        return JsonResponse::data(['organizations' => $this->platform->organizations()]);
    }

    public function support(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data($this->platform->support((int) $request->attribute('platform_user')['id'], (int) $id));
    }

    public function audit(Request $request): JsonResponse
    {
        return JsonResponse::data(['entries' => $this->platform->auditLog()]);
    }
}
