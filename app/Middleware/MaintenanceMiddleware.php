<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Config;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;

/**
 * Onderhoudsmodus (Sprint 11, bij een verhuis: docs/VERHUIS-HOSTING.md). Met MAINTENANCE_MODE=true
 * krijgt elke aanvraag HTTP 503, behalve /api/health. Zo kan er tijdens de omschakeling niets
 * meer bijkomen in de oude database. De kassa toont de melding en probeert later opnieuw.
 */
final class MaintenanceMiddleware implements MiddlewareInterface
{
    public const MESSAGE = 'HorecaPOS is even in onderhoud (verhuis). Werk verder op papier; probeer het straks opnieuw.';

    public function __construct(private Config $config)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        if (!(bool) $this->config->get('app.maintenance', false) || $request->path() === '/api/health') {
            return $next($request);
        }
        if (str_starts_with($request->path(), '/api/')) {
            $response = JsonResponse::error('maintenance', self::MESSAGE, 503);
        } else {
            $response = new Response('<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Onderhoud</title>'
                . '<h1>Onderhoud</h1><p>' . htmlspecialchars(self::MESSAGE) . '</p>', 503, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        $response->setHeader('Retry-After', '300');
        $response->setHeader('Cache-Control', 'no-store');

        return $response;
    }
}
