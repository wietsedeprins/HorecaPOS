<?php

declare(strict_types=1);

namespace App\Modules\Organization;

use App\Core\Config;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;

/** Zelf aanmelden (Sprint 10). Zolang SIGNUP_ENABLED uit staat, antwoorden de POST-routes 404. */
final class SignupController
{
    public function __construct(private SignupService $signup, private Config $config)
    {
    }

    public function info(Request $request): JsonResponse
    {
        return JsonResponse::data([
            'enabled' => $this->signup->enabled(),
            'trial_days' => (int) $this->config->get('saas.trial_days', 15),
            'price_cents' => (int) $this->config->get('saas.price_cents', 2000),
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $this->signup->start($request, $request->all());

        return JsonResponse::data(['message' => 'Bijna klaar: we stuurden een e-mail met een bevestigingslink (24 uur geldig). Kijk ook bij spam.'], 202);
    }

    public function confirm(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $token = (string) $in->string('token', true, 100);
        $in->validate();

        return JsonResponse::data($this->signup->confirm($token) + ['message' => 'Je vereniging is aangemaakt. Meld je aan en stel je tweestapsverificatie in.'], 201);
    }
}
