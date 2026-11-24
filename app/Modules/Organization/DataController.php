<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Http\FileResponse;
use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Modules\Access\AuthContext;
use App\Modules\Access\Permission;
use App\Modules\Users\UserRepository;
use App\Services\Security\PasswordHasher;
use App\Services\Security\RateLimiter;

/** Sprint 10: volledige export en nulstelling van de eigen organisatie (alleen de eigenaar). */
final class DataController
{
    public function __construct(
        private OrganizationData $data,
        private UserRepository $users,
        private PasswordHasher $hasher,
        private RateLimiter $limiter,
    ) {
    }

    public function export(Request $request): FileResponse
    {
        $ctx = $this->owner($request);
        if ($this->limiter->hit('org-export:' . $ctx->organizationId, 10, 3600, 3600)) {
            throw HttpException::tooManyAttempts(3600);
        }
        $path = $this->data->export($ctx->organizationId, $ctx->userId);

        return new FileResponse($path, 'horecapos-export-' . gmdate('Y-m-d') . '.zip', 'application/zip');
    }

    public function reset(Request $request): JsonResponse
    {
        $ctx = $this->owner($request);
        $body = $request->all();
        if ($this->limiter->hit('org-reset:' . $ctx->userId, 5, 3600, 3600)) {
            throw HttpException::tooManyAttempts(3600);
        }
        $user = $this->users->find($ctx->organizationId, (int) $ctx->userId);
        if ($user === null || $user['password_hash'] === null || !$this->hasher->verify((string) ($body['password'] ?? ''), (string) $user['password_hash'])) {
            throw new HttpException(401, 'invalid_password', 'Wachtwoord klopt niet.');
        }
        $this->data->reset($ctx->organizationId, (int) $ctx->userId, (string) ($body['confirm'] ?? ''));

        return JsonResponse::data(['reset' => true]);
    }

    private function owner(Request $request): AuthContext
    {
        /** @var AuthContext $ctx */
        $ctx = $request->attribute('auth');
        if (!$ctx->can(Permission::ORGANIZATION_MANAGE)) {
            throw HttpException::forbidden('Alleen de eigenaar kan alle gegevens exporteren of wissen.');
        }

        return $ctx;
    }
}
