<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Http\HttpException;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Auth\StaffAuth;

/**
 * Vereist een aangemelde medewerker (PIN) op het gekoppelde toestel. Gebruik na RequireDeviceMiddleware.
 * Zet request-attribuut "staff" (id, display_name, permissions).
 */
final class RequireStaffMiddleware implements MiddlewareInterface
{
    public function __construct(private StaffAuth $staff)
    {
    }

    public function process(Request $request, callable $next): Response
    {
        $staff = $this->staff->current($request, $request->attribute('device'));
        if ($staff === null) {
            throw new HttpException(401, 'staff_locked', 'Meld je aan met je PIN.');
        }

        return $next($request->withAttribute('staff', $staff));
    }
}
