<?php

declare(strict_types=1);

namespace App\Modules\Kiosk;

use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Catalog\ProductImages;

/** Sprint 25: API van de kiosk (gekoppeld toestel van het type kiosk, geen personeel). */
final class KioskController
{
    public function __construct(private KioskService $kiosk, private ProductImages $images)
    {
    }

    public function state(Request $request): JsonResponse
    {
        return JsonResponse::data($this->kiosk->state($request->attribute('device')));
    }

    public function create(Request $request): JsonResponse
    {
        return JsonResponse::data($this->kiosk->create($request->attribute('device'), $request->all()), 201);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->kiosk->show($request->attribute('device'), $uuid));
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->kiosk->cancel($request->attribute('device'), $uuid));
    }

    /** Foto van een product (alleen producten die op de kiosk staan). */
    public function image(Request $request, string $id): Response
    {
        $device = $request->attribute('device');
        if ($device['type'] !== 'kiosk') {
            throw HttpException::forbidden('Dit toestel is geen kiosk.');
        }
        $img = $this->images->get((int) $device['organization_id'], (int) $id) ?? throw HttpException::notFound();
        $cache = $request->query('v') === $img[2] ? 'private, max-age=604800, immutable' : 'private, no-cache';

        return new Response($img[0], 200, ['Content-Type' => $img[1], 'Cache-Control' => $cache, 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'"]);
    }
}
