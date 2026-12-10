<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Http\Input;
use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Session\SessionManager;

/**
 * Endpoints die het toestel zelf aanroept (koppelen, tegels, PIN, vergrendelen).
 */
final class DeviceController
{
    public function __construct(
        private DeviceAuth $deviceAuth,
        private StaffAuth $staff,
        private SessionManager $session,
    ) {
    }

    /** POST /api/v1/device/pair */
    public function pair(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $code = $in->string('code', true, 20);
        $in->validate();

        $response = JsonResponse::data([]);
        $device = $this->deviceAuth->pair($request, (string) $code, $response);
        $paired = JsonResponse::data(['device' => ['id' => (int) $device['id'], 'name' => $device['name'], 'type' => $device['type']]]);
        foreach ($response->cookies() as $name => $cookie) {
            $paired->setCookie($name, $cookie['value'], $cookie['options']);
        }

        return $paired;
    }

    /** GET /api/v1/device — toestelinfo, tegels en huidige medewerker. */
    public function show(Request $request): JsonResponse
    {
        $device = $request->attribute('device');

        return JsonResponse::data([
            'device' => ['id' => $device['id'], 'name' => $device['name'], 'type' => $device['type']],
            'location' => ['id' => $device['location_id'], 'name' => $device['location_name'], 'auto_lock_seconds' => $device['staff_auto_lock_seconds']],
            'tiles' => $this->staff->tiles($device),
            'staff' => $this->staff->current($request, $device),
        ]);
    }

    /** POST /api/v1/device/staff/login */
    public function staffLogin(Request $request): JsonResponse
    {
        $in = new Input($request->all());
        $userId = $in->int('user_id', true, 1);
        $pin = $in->secret('pin', true, 6);
        $newPin = $in->secret('new_pin', false, 6); // Sprint 18: PIN vervangen bij het aanmelden
        $in->validate();

        $staff = $this->staff->login($request->attribute('device'), (int) $userId, (string) $pin, $newPin !== null && $newPin !== '' ? (string) $newPin : null);

        // Sessie-ID is vernieuwd: nieuw CSRF-token meegeven.
        return JsonResponse::data(['staff' => $staff, 'csrf_token' => $this->session->csrfToken()]);
    }

    /** GET /api/v1/device/staff */
    public function staffCurrent(Request $request): JsonResponse
    {
        return JsonResponse::data(['staff' => $this->staff->current($request, $request->attribute('device'))]);
    }

    /** POST /api/v1/device/staff/lock */
    public function staffLock(Request $request): JsonResponse
    {
        $this->staff->lock($request->attribute('device'));

        return JsonResponse::data(['locked' => true, 'csrf_token' => $this->session->csrfToken()]);
    }
}
