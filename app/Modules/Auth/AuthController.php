<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Session\SessionManager;
use App\Modules\Access\AuthContext;
use App\Modules\Organization\OrganizationRepository;
use App\Modules\Users\UserService;

final class AuthController
{
    public function __construct(
        private BackofficeAuth $auth,
        private SessionManager $session,
        private OrganizationRepository $organizations,
        private UserService $users,
        private MfaService $mfa,
        private \App\Modules\Organization\Features $features,
    ) {
    }

    /** GET /api/v1/auth/csrf — CSRF-token voor deze sessie (maakt zo nodig een sessie aan). */
    public function csrf(Request $request): JsonResponse
    {
        return JsonResponse::data(['csrf_token' => $this->session->csrfToken()]);
    }

    /** POST /api/v1/auth/login */
    public function login(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $email = $in->email('email', true);
        $password = $in->secret('password', true);
        $in->validate();

        $result = $this->auth->login($request, (string) $email, (string) $password);

        // Nog niet aangemeld: eerst de code (of instellen van tweestapsverificatie).
        return JsonResponse::data(['next' => $result['state'], 'csrf_token' => $this->session->csrfToken()]);
    }

    /** POST /api/v1/auth/mfa/verify — code of herstelcode na het wachtwoord. */
    public function mfaVerify(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $code = $in->string('code', true, 20);
        $in->validate();
        $ctx = $this->auth->completeMfa((string) $code);

        return JsonResponse::data($this->describe($ctx) + ['csrf_token' => $this->session->csrfToken()]);
    }

    /** POST /api/v1/auth/mfa/enroll — nieuw geheim + QR-code (alleen in de half aangemelde sessie). */
    public function mfaEnrollStart(Request $request): JsonResponse
    {
        return JsonResponse::data($this->auth->startEnrollment());
    }

    /** POST /api/v1/auth/mfa/enroll/confirm — eerste code; geeft herstelcodes (eenmalig). */
    public function mfaEnrollConfirm(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $code = $in->string('code', true, 10);
        $in->validate();
        $result = $this->auth->confirmEnrollment((string) $code);

        return JsonResponse::data($this->describe($result['context']) + [
            'recovery_codes' => $result['recovery_codes'],
            'csrf_token' => $this->session->csrfToken(),
        ]);
    }

    /** POST /api/v1/auth/mfa/recovery-codes — nieuwe herstelcodes (vereist een geldige code). */
    public function mfaRecoveryCodes(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $code = $in->string('code', true, 20);
        $in->validate();

        return JsonResponse::data(['recovery_codes' => $this->mfa->regenerateRecoveryCodes($request->attribute('auth'), (string) $code)]);
    }

    /** POST /api/v1/auth/logout */
    public function logout(Request $request): JsonResponse
    {
        $this->auth->logout();

        return JsonResponse::data(['logged_out' => true, 'csrf_token' => $this->session->csrfToken()]);
    }

    /** GET /api/v1/auth/me */
    public function me(Request $request): JsonResponse
    {
        return JsonResponse::data($this->describe($request->attribute('auth')));
    }

    /** PUT /api/v1/auth/password — eigen wachtwoord wijzigen. */
    public function changePassword(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        $in = new Input($request->all());
        $current = $in->secret('current_password', true);
        $new = $in->secret('new_password', true);
        $in->validate();

        $this->users->changeOwnPassword($ctx, (string) $current, (string) $new);
        $this->auth->refreshSessionVersion($ctx->organizationId, $ctx->userId);

        return JsonResponse::data(['changed' => true]);
    }

    /** PUT /api/v1/auth/pin — eigen kassa-PIN instellen. */
    public function changePin(Request $request): JsonResponse
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        $in = new Input($request->all());
        $pin = $in->secret('pin', true, 6);
        $in->validate();

        $this->users->setPin($ctx, $ctx->userId, (string) $pin);
        $this->auth->refreshSessionVersion($ctx->organizationId, $ctx->userId);

        return JsonResponse::data(['changed' => true]);
    }

    /** @return array<string, mixed> */
    private function describe(AuthContext $ctx): array
    {
        $org = $this->organizations->find($ctx->organizationId);
        $locations = [];
        foreach ($this->organizations->locations($ctx->organizationId, array_keys($ctx->locations)) as $location) {
            $access = $ctx->locations[$location['id']];
            $locations[] = [
                'id' => $location['id'],
                'name' => $location['name'],
                'role' => ['id' => $access['role_id'], 'code' => $access['role_code'], 'name' => $access['role_name']],
                'permissions' => $access['permissions'],
                'closed' => $access['closed'] ?? false,
            ];
        }

        return [
            'user' => ['id' => $ctx->userId, 'display_name' => $ctx->displayName, 'email' => $ctx->email],
            'mfa' => ['enabled' => true, 'recovery_codes_left' => $this->mfa->recoveryCodesLeft($ctx->organizationId, $ctx->userId)],
            'organization' => ['id' => $ctx->organizationId, 'name' => $org['name'] ?? ''],
            'features' => $this->features->get($ctx->organizationId),
            'locations' => $locations,
            // Verlopen sessie: Beheer meldt zich zelf af (geen oude gegevens op het scherm).
            'session' => $this->session->timeouts(),
        ];
    }
}
