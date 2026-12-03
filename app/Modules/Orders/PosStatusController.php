<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use App\Core\Http\HttpException;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Printing\PrintService;
use App\Modules\Stock\StockService;
use App\Modules\Terminals\TerminalService;

/**
 * Sprint 18 (C): GET /api/v1/pos/status — printers, betaalterminal en lage voorraad in één
 * aanvraag, in plaats van drie aparte om de 20 seconden. Met ETag: als er niets veranderde,
 * antwoordt de server 304 zonder inhoud.
 */
final class PosStatusController
{
    private const POS_TYPES = ['pos', 'tablet', 'handheld'];

    public function __construct(
        private PrintService $printing,
        private TerminalService $terminals,
        private StockService $stock,
    ) {
    }

    public function status(Request $request): Response
    {
        $device = $request->attribute('device');
        if (!in_array($device['type'], self::POS_TYPES, true)) {
            throw HttpException::forbidden('Alleen op een kassa, tablet of handheld.');
        }
        $org = (int) $device['organization_id'];
        $loc = (int) $device['location_id'];
        $printer = $this->printing->devicePrinter($device, false);
        $data = [
            'printers' => [
                'problems' => $this->printing->problems($org, $loc),
                'receipt_printer' => $printer !== null ? ['name' => $printer['name'], 'auto' => $printer['auto'], 'has_drawer' => $printer['has_drawer']] : null,
            ],
            'terminal' => $this->terminals->deviceInfo($device),
            'stock_low' => $this->stock->enabled($org) ? $this->stock->low($org, $loc) : [],
        ];
        $etag = '"s' . substr(hash('sha256', (string) json_encode($data)), 0, 32) . '"';
        $response = $request->header('if-none-match') === $etag ? new Response('', 304) : JsonResponse::data($data);
        $response->setHeader('ETag', $etag);
        $response->setHeader('Cache-Control', 'private, no-cache');

        return $response;
    }
}
