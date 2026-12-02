<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;

/** Endpoints voor kassa/tablet (bestellen) en keukenscherm (KDS). */
final class PosController
{
    private const POS_TYPES = ['pos', 'tablet', 'handheld'];

    public function __construct(
        private OrderService $orders,
        private OrderRepository $repository,
    ) {
    }

    /** GET /api/v1/pos/floor — tafels met status; 304 als er niets veranderd is. */
    public function floor(Request $request): Response
    {
        $device = $this->posDevice($request);
        $etag = $this->orders->floorEtag($device);

        return $this->conditional($request, $etag, fn (): array => $this->orders->floor($device));
    }

    /** GET /api/v1/pos/favorites — meest verkochte producten (laatste 30 dagen) voor de tab "★ Vaak". */
    public function favorites(Request $request): JsonResponse
    {
        return JsonResponse::data(['product_ids' => $this->orders->favorites($this->posDevice($request))]);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->orders->show($this->posDevice($request), $uuid));
    }

    public function send(Request $request, string $uuid): JsonResponse
    {
        $result = $this->orders->send($this->posDevice($request), $request->attribute('staff'), $uuid, $request->all());

        return JsonResponse::data($result, ($result['created'] ?? false) ? 201 : 200);
    }

    public function voidLine(Request $request, string $id): JsonResponse
    {
        return JsonResponse::data($this->orders->voidLine($this->posDevice($request), $request->attribute('staff'), (int) $id, $request->all()));
    }

    public function cancel(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->orders->cancelOrder($this->posDevice($request), $request->attribute('staff'), $uuid, $request->all()));
    }

    public function move(Request $request, string $uuid): JsonResponse
    {
        $in = new Input($request->all());
        $tableId = $in->int('table_id', true, 1);
        $in->validate();

        return JsonResponse::data($this->orders->moveOrder($this->posDevice($request), $request->attribute('staff'), $uuid, (int) $tableId));
    }

    /** Sprint 9: ledenprijs aan/uit voor nieuwe regels van deze bestelling. */
    public function member(Request $request, string $uuid): JsonResponse
    {
        $body = $request->all();
        $memberId = isset($body['member_id']) && is_int($body['member_id']) ? $body['member_id'] : null;

        return JsonResponse::data($this->orders->setMember($this->posDevice($request), $request->attribute('staff'), $uuid, ($body['is_member'] ?? false) === true, $memberId));
    }

    /** Tafels samenvoegen zonder af te rekenen: de bestelling {uuid} krijgt alles van source_uuid. */
    public function merge(Request $request, string $uuid): JsonResponse
    {
        $in = new Input($request->all());
        $source = $in->string('source_uuid', true, 36);
        $in->validate();

        return JsonResponse::data($this->orders->mergeOrder($this->posDevice($request), $request->attribute('staff'), $uuid, (string) $source));
    }

    /** Sprint 14: naam van de rekening en aantal gasten. */
    public function label(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->orders->setLabel($this->posDevice($request), $request->attribute('staff'), $uuid, $request->all()));
    }

    /** Sprint 14: tafel splitsen (nieuwe rekening op dezelfde tafel, met de gekozen regels). */
    public function split(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->orders->split($this->posDevice($request), $request->attribute('staff'), $uuid, $request->all()));
    }

    /** Sprint 14: regels naar een andere rekening. */
    public function moveLines(Request $request, string $uuid): JsonResponse
    {
        return JsonResponse::data($this->orders->moveLines($this->posDevice($request), $request->attribute('staff'), $uuid, $request->all()));
    }

    /** Status van een verzending wijzigen (opgediend vanaf de tablet, of keuken). */
    public function sendStatus(Request $request, string $id): JsonResponse
    {
        $in = new Input($request->all());
        $status = $in->string('status', true, 16);
        $in->validate();
        $this->orders->setSendStatus($request->attribute('device'), $request->attribute('staff'), (int) $id, (string) $status);

        return JsonResponse::data(['status' => $status]);
    }

    /** GET /api/v1/kds — actieve keukenbonnen voor de afdelingen van dit scherm. */
    public function kds(Request $request): Response
    {
        $device = $request->attribute('device');
        if ($device['type'] !== 'kds') {
            throw HttpException::forbidden('Dit toestel is geen keukenscherm.');
        }
        $areas = $this->repository->deviceAreas($device['organization_id'], $device['id']);
        $etag = '"kds-' . substr(hash('sha256', $device['location_id'] . '|' . $this->repository->maxEventId($device['location_id']) . '|' . json_encode($areas)), 0, 32) . '"';

        return $this->conditional($request, $etag, fn (): array => [
            'sends' => $this->repository->kdsSends($device['organization_id'], $device['location_id'], $areas),
            'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /** @param callable(): array<string, mixed> $build */
    private function conditional(Request $request, string $etag, callable $build): Response
    {
        $response = $request->header('if-none-match') === $etag ? new Response('', 304) : JsonResponse::data($build());
        $response->setHeader('ETag', $etag);
        $response->setHeader('Cache-Control', 'private, no-cache');

        return $response;
    }

    /** @return array<string, mixed> */
    private function posDevice(Request $request): array
    {
        $device = $request->attribute('device');
        if (!in_array($device['type'], self::POS_TYPES, true)) {
            throw HttpException::forbidden('Bestellen kan alleen op een kassa, tablet of handheld.');
        }

        return $device;
    }
}
