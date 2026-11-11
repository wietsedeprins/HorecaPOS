<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Auth\DeviceAuth;

/**
 * Vereist een gekoppeld, actief toestel (token-cookie). Zet request-attribuut "device".
 */
final class RequireDeviceMiddleware implements MiddlewareInterface
{
    public function __construct(private DeviceAuth $devices)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $device = $this->devices->current($request);
        if ($device === null) {
            throw new HttpException(401, 'device_not_paired', 'Dit toestel is niet (meer) gekoppeld.');
        }

        return $next($request->withAttribute('device', $device));
    }
}
