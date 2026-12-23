<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\ValidationException;
use App\Modules\Access\Authorizer;
use App\Modules\Access\Permission;
use App\Services\Security\RateLimiter;

/**
 * - Kassa (toestel + medewerker): terminal van dit toestel, betaling starten, status, annuleren.
 * - Webhook van SumUp (geen sessie; geheim in de URL; inhoud niet vertrouwd).
 * - Beheer (terminals.manage): aanbieder, terminals koppelen, toewijzen, betalingen zonder ticket.
 */
final class TerminalsController
{
    private const POS_TYPES = ['pos', 'tablet', 'handheld'];

    public function __construct(
        private TerminalService $terminals,
        private Authorizer $authorizer,
        private RateLimiter $limiter,
        private Config $config,
    ) {
    }

    // ---------------------------------------------------------------- kassa

    public function info(Request $request): JsonResponse
    {
        return JsonResponse::data($this->terminals->deviceInfo($this->posDevice($request)));
    }

    public function start(Request $request): JsonResponse
    {
        $view = $this->terminals->start($this->posDevice($request), $request->attribute('staff'), $request->all());

        return JsonResponse::data($view, $view['status'] === 'pending' ? 201 : 200);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->terminals->show($this->posDevice($request), $uuid));
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->terminals->cancel($this->posDevice($request), $uuid));
    }

    // ---------------------------------------------------------------- webhook

    public function webhook(Request $request, string $token): JsonResponse
    {
        $trust = (bool) $this->config->get('app.trust_proxy', false);
        if ($this->limiter->hit('webhook:' . $request->ip($trust), 120, 60, 60)) {
            throw HttpException::tooManyAttempts(60);
        }
        if (strlen($token) >= 20 && strlen($token) <= 64) {
            $this->terminals->webhook($token, $request->all());
        }

        return JsonResponse::data(['ok' => true]);
    }

    // ---------------------------------------------------------------- beheer

    public function index(Request $request): JsonResponse
    {
        $in = new Input(['location_id' => $request->query('location_id')]);
        $locationId = (int) $in->int('location_id', true, 1);
        $in->validate();
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE, $locationId);

        return JsonResponse::data($this->terminals->settings($ctx->organizationId, $locationId));
    }

    public function saveProvider(Request $request): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE);
        $this->terminals->saveProvider($ctx->organizationId, $ctx->userId, $request->all());

        return JsonResponse::data(['saved' => true]);
    }

    /** Sprint 26: Mollie-sleutel voor de QR-betaling op de kiosk. */
    public function saveQrKey(Request $request): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE);
        $this->terminals->saveQrKey($ctx->organizationId, $ctx->userId, $request->all());

        return JsonResponse::data(['saved' => true]);
    }

    public function test(Request $request): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE);

        return JsonResponse::data($this->terminals->testConnection($ctx->organizationId));
    }

    public function pair(Request $request): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $in = new Input($request->all());
        $locationId = (int) $in->int('location_id', true, 1);
        $code = (string) $in->string('pairing_code', false, 20);
        $name = (string) $in->string('name', true, 60, 1);
        $in->validate();
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE, $locationId);

        return JsonResponse::data($this->terminals->pair($ctx->organizationId, $ctx->userId, $locationId, $code, $name), 201);
    }

    public function status(Request $request, string $id): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE, $this->terminals->locationOf($ctx->organizationId, 'terminal', (int) $id));

        return JsonResponse::data($this->terminals->terminalStatus($ctx->organizationId, (int) $id));
    }

    public function remove(Request $request, string $id): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE, $this->terminals->locationOf($ctx->organizationId, 'terminal', (int) $id));
        $this->terminals->removeTerminal($ctx->organizationId, $ctx->userId, (int) $id);

        return JsonResponse::data(['removed' => true]);
    }

    public function assign(Request $request): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $in = new Input($request->all());
        $deviceId = (int) $in->int('device_id', true, 1);
        $terminalId = $in->int('terminal_id', false, 1);
        $in->validate();
        $device = $this->terminals->terminalOfDeviceForAdmin($ctx->organizationId, $deviceId);
        if ($device === null || !in_array($device['type'], [...self::POS_TYPES, 'kiosk'], true)) { // Sprint 25: ook een kiosk
            throw ValidationException::field('device_id', 'Kies een kassa, tablet, handheld of kiosk.');
        }
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE, $device['location_id']);
        $this->terminals->assign($ctx->organizationId, $ctx->userId, $deviceId, $terminalId, $device['location_id']);

        return JsonResponse::data(['assigned' => true]);
    }

    public function resolve(Request $request, string $id): JsonResponse
    {
        $ctx = $request->attribute('auth');
        $this->authorizer->require($ctx, Permission::TERMINALS_MANAGE, $this->terminals->locationOf($ctx->organizationId, 'payment', (int) $id));
        $in = new Input($request->all());
        $note = (string) $in->string('note', true, 200, 3);
        $in->validate();
        $this->terminals->resolve($ctx->organizationId, $ctx->userId, (int) $id, $note);

        return JsonResponse::data(['resolved' => true]);
    }

    /** @return array<string, mixed> */
    private function posDevice(Request $request): array
    {
        $device = $request->attribute('device');
        if (!in_array($device['type'], self::POS_TYPES, true)) {
            throw HttpException::forbidden('Betalen kan alleen op een kassa, tablet of handheld.');
        }

        return $device;
    }
}
