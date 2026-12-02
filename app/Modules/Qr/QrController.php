<?php

declare(strict_types=1);

namespace App\Modules\Qr;

use App\Core\Config;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;

/** Sprint 14: bestellen via QR (gast zonder account, kassa en Beheer). */
final class QrController
{
    private const POS_TYPES = ['pos', 'tablet', 'handheld'];

    public function __construct(
        private QrService $qr,
        private Config $config,
    ) {
    }

    // ---------------------------------------------------------------- gast (geen sessie, geen cookies)

    public function menu(Request $request, string $token): JsonResponse
    {
        return $this->guest(JsonResponse::data($this->qr->menu($token, $this->ip($request))));
    }

    public function place(Request $request, string $token): JsonResponse
    {
        return $this->guest(JsonResponse::data($this->qr->place($token, $request->all(), $this->ip($request)), 201));
    }

    public function status(Request $request, string $token, string $id): JsonResponse
    {
        return $this->guest(JsonResponse::data($this->qr->status($token, $id, $this->ip($request))));
    }

    // ---------------------------------------------------------------- kassa

    public function posList(Request $request): JsonResponse
    {
        return JsonResponse::data($this->qr->forPos($this->posDevice($request), $request->attribute('staff')));
    }

    public function posAccept(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data($this->qr->accept($this->posDevice($request), $request->attribute('staff'), (int) $id, $request->all()));
    }

    public function posReject(Request $request, string $id): JsonResponse
    {
        $this->qr->reject($this->posDevice($request), $request->attribute('staff'), (int) $id, $request->all());

        return JsonResponse::data(['rejected' => true]);
    }

    // ---------------------------------------------------------------- beheer

    public function admin(Request $request): JsonResponse
    {
        return JsonResponse::data($this->qr->admin($request->attribute('auth'), $this->location($request)));
    }

    public function settings(Request $request): JsonResponse
    {
        return JsonResponse::data($this->qr->saveSettings($request->attribute('auth'), $this->location($request), $request->all()));
    }

    public function table(Request $request, string $id): JsonResponse
    {
        $on = $request->all()['qr_enabled'] ?? null;
        if (!is_bool($on)) {
            throw \App\Core\Http\ValidationException::field('qr_enabled', 'Moet true of false zijn.');
        }
        $this->qr->setTableEnabled($request->attribute('auth'), (int) $id, $on);

        return JsonResponse::data(['qr_enabled' => $on]);
    }

    public function newCode(Request $request, string $id): JsonResponse
    {
        $this->qr->newCode($request->attribute('auth'), (int) $id);

        return JsonResponse::data(['replaced' => 1]);
    }

    public function newCodes(Request $request): JsonResponse
    {
        return JsonResponse::data(['replaced' => $this->qr->newCodes($request->attribute('auth'), $this->location($request))]);
    }

    public function cards(Request $request): JsonResponse
    {
        return JsonResponse::data($this->qr->cards($request->attribute('auth'), $this->location($request)));
    }

    public function createPoint(Request $request): JsonResponse
    {
        return JsonResponse::data(['id' => $this->qr->savePoint($request->attribute('auth'), $this->location($request), null, $request->all())], 201);
    }

    public function updatePoint(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data(['id' => $this->qr->savePoint($request->attribute('auth'), 0, (int) $id, $request->all())]);
    }

    public function newPointCode(Request $request, string $id): JsonResponse
    {
        $this->qr->newPointCode($request->attribute('auth'), (int) $id);

        return JsonResponse::data(['replaced' => 1]);
    }

    private function location(Request $request): int
    {
        $in = new Input(['location_id' => $request->query('location_id')]);
        $id = $in->int('location_id', true, 1);
        $in->validate();

        return (int) $id;
    }

    /** @return array<string, mixed> */
    private function posDevice(Request $request): array
    {
        $device = $request->attribute('device');
        if (!in_array($device['type'], self::POS_TYPES, true)) {
            throw HttpException::forbidden('QR-bestellingen behandelen kan alleen op een kassa, tablet of handheld.');
        }

        return $device;
    }

    private function ip(Request $request): string
    {
        return $request->ip((bool) $this->config->get('app.trust_proxy', false));
    }

    private function guest(JsonResponse $r): JsonResponse
    {
        $r->setHeader('Cache-Control', 'no-store');
        $r->setHeader('X-Robots-Tag', 'noindex, nofollow');

        return $r;
    }
}
