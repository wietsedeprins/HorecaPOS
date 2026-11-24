<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;

/** Wachtwoord vergeten (Sprint 10). */
final class RecoveryController
{
    public function __construct(private PasswordReset $reset, private EmailTokens $tokens)
    {
    }

    public function forgot(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $email = (string) $in->string('email', true, 190);
        $in->validate();
        $this->reset->request($request, $email);

        return JsonResponse::data(['message' => 'Als dit e-mailadres bij een account hoort, krijg je binnen enkele minuten een e-mail met een link (1 uur geldig). Kijk ook bij spam.']);
    }

    public function check(Request $request): JsonResponse
    {
        return JsonResponse::data(['valid' => $this->tokens->isValid('reset', (string) $request->query('token', ''))]);
    }

    public function reset(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $token = (string) $in->string('token', true, 100);
        $password = (string) $in->secret('password', true, 200);
        $in->validate();
        $this->reset->reset($token, $password);

        return JsonResponse::data(['message' => 'Je wachtwoord is gewijzigd. Meld je nu aan.']);
    }
}
