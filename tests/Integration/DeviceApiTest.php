<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Auth\DeviceAuth;
use Tests\Support\TestClient;

final class DeviceApiTest extends ApiTestCase
{
    /** @return array{0: TestClient, 1: int} gekoppeld toestel + device-id */
    private function pairedDevice(TestClient $admin, int $location, string $type = 'pos', string $ip = '192.0.2.50'): array
    {
        $created = $admin->json('POST', '/api/v1/devices', ['location_id' => $location, 'name' => 'Kassa ' . $type, 'type' => $type])['data'];
        $device = $this->client($ip);
        $device->json('POST', '/api/v1/device/pair', ['code' => strtolower($created['pairing_code'])]); // hoofdletterongevoelig

        return [$device, $created['device_id']];
    }

    public function testPairingSetsSecureDeviceCookieAndCodeIsSingleUse(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $created = $owner->json('POST', '/api/v1/devices', ['location_id' => $o['location'], 'name' => 'Kassa toog', 'type' => 'pos']);
        self::assertSame(201, $owner->status());
        $code = $created['data']['pairing_code'];
        self::assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}$/', $code);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_devices WHERE pairing_code_hash = ?', [$code])->fetchColumn(), 'Code niet leesbaar opgeslagen');

        $device = $this->client('192.0.2.50');
        $device->json('POST', '/api/v1/device/pair', ['code' => $code]);
        self::assertSame(200, $device->status());
        $cookie = $device->last->cookies()[DeviceAuth::COOKIE];
        self::assertTrue($cookie['options']['httponly']);
        self::assertTrue($cookie['options']['secure']);
        self::assertSame('Strict', $cookie['options']['samesite']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_devices WHERE token_hash = ?', [hash('sha256', $cookie['value'])])->fetchColumn());

        $info = $device->json('GET', '/api/v1/device')['data'];
        self::assertSame('Kassa toog', $info['device']['name']);
        self::assertNull($info['staff']);

        $other = $this->client('192.0.2.51');
        $other->json('POST', '/api/v1/device/pair', ['code' => $code]);
        self::assertSame(422, $other->status(), 'Code is eenmalig');
        self::assertContains('device.paired', $this->auditActions($o['org']));
    }

    public function testPairingCodeExpiresAfterTenMinutes(): void
    {
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $code = $owner->json('POST', '/api/v1/devices', ['location_id' => $o['location'], 'name' => 'Tablet', 'type' => 'tablet'])['data']['pairing_code'];
        $this->clock->advance(601);
        $device = $this->client();
        $device->json('POST', '/api/v1/device/pair', ['code' => $code]);
        self::assertSame(422, $device->status());
    }

    public function testPairingIsThrottledPerIp(): void
    {
        $this->bootstrapOrganization();
        $attacker = $this->client('203.0.113.9');
        for ($i = 0; $i < 10; $i++) {
            $attacker->json('POST', '/api/v1/device/pair', ['code' => 'AAAA-AAA' . ($i % 8 + 2)]);
        }
        $attacker->json('POST', '/api/v1/device/pair', ['code' => 'BBBB-BBBB']);
        self::assertSame(429, $attacker->status());
    }

    public function testTilesShowOnlyStaffAllowedOnThisDeviceType(): void
    {
        $o = $this->bootstrapOrganization();
        $this->createUser($o['org'], $o['location'], 'waiter', 'Kelner', null, '4826');
        $this->createUser($o['org'], $o['location'], 'kitchen', 'Kok', null, '593712');
        $this->createUser($o['org'], $o['location'], 'waiter', 'Zonder PIN');
        $owner = $this->login('eigenaar@example.test');

        [$pos] = $this->pairedDevice($owner, $o['location'], 'pos');
        self::assertSame(['Kelner'], array_column($pos->json('GET', '/api/v1/device')['data']['tiles'], 'display_name'));

        [$kds] = $this->pairedDevice($owner, $o['location'], 'kds', '192.0.2.60');
        self::assertSame(['Kok'], array_column($kds->json('GET', '/api/v1/device')['data']['tiles'], 'display_name'));
    }

    public function testPinLoginAutoLockAndManualLock(): void
    {
        $o = $this->bootstrapOrganization();
        $waiter = $this->createUser($o['org'], $o['location'], 'waiter', 'Kelner', null, '4826');
        $owner = $this->login('eigenaar@example.test');
        [$device] = $this->pairedDevice($owner, $o['location']);

        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => '0000']);
        self::assertSame(401, $device->status());
        $generation = $device->session->generation();

        $body = $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => '4826']);
        self::assertSame(200, $device->status());
        self::assertSame('Kelner', $body['data']['staff']['display_name']);
        self::assertGreaterThan($generation, $device->session->generation(), 'Sessie-ID vernieuwd');

        $this->clock->advance(30);
        self::assertSame($waiter, $device->json('GET', '/api/v1/device/staff')['data']['staff']['id'], 'Activiteit verlengt');
        $this->clock->advance(45);
        self::assertNotNull($device->json('GET', '/api/v1/device/staff')['data']['staff'], '45 s na laatste activiteit: nog aangemeld');
        $this->clock->advance(61);
        self::assertNull($device->json('GET', '/api/v1/device/staff')['data']['staff'], 'Na 60 s inactiviteit vergrendeld');

        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => '4826']);
        $device->json('POST', '/api/v1/device/staff/lock');
        self::assertSame(200, $device->status(), 'Vergrendelen werkt direct na login (nieuw CSRF-token)');
        self::assertNull($device->json('GET', '/api/v1/device/staff')['data']['staff']);
        self::assertContains('auth.pin.failed', $this->auditActions($o['org']));
        self::assertContains('auth.pin.succeeded', $this->auditActions($o['org']));
    }

    public function testFiveWrongPinsLockFiveMinutes(): void
    {
        $o = $this->bootstrapOrganization();
        $waiter = $this->createUser($o['org'], $o['location'], 'waiter', 'Kelner', null, '4826');
        $owner = $this->login('eigenaar@example.test');
        [$device] = $this->pairedDevice($owner, $o['location']);

        foreach (['1111', '2222', '3333', '4444', '5555'] as $pin) {
            $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => $pin]);
        }
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => '4826']);
        self::assertSame(429, $device->status());
        self::assertContains('auth.pin.locked', $this->auditActions($o['org']));

        $this->clock->advance(301);
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => '4826']);
        self::assertSame(200, $device->status());
    }

    public function testPinDoesNotWorkWithoutDeviceOrForOtherOrganization(): void
    {
        $a = $this->bootstrapOrganization('Zaak A', 'a@example.test');
        $b = $this->bootstrapOrganization('Zaak B', 'b@example.test');
        $userB = $this->createUser($b['org'], $b['location'], 'waiter', 'B', null, '4826');
        $waiterA = $this->createUser($a['org'], $a['location'], 'waiter', 'A', null, '4826');

        $browser = $this->client();
        $browser->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiterA, 'pin' => '4826']);
        self::assertSame(401, $browser->status(), 'Geen gekoppeld toestel');
        self::assertSame('device_not_paired', json_decode($browser->last->content(), true)['error']['code']);

        [$deviceA] = $this->pairedDevice($this->login('a@example.test'), $a['location']);
        $deviceA->json('POST', '/api/v1/device/staff/login', ['user_id' => $userB, 'pin' => '4826']);
        self::assertSame(401, $deviceA->status(), 'Gebruiker van andere organisatie');
    }

    public function testKitchenStaffCannotLogInOnPosDevice(): void
    {
        $o = $this->bootstrapOrganization();
        $cook = $this->createUser($o['org'], $o['location'], 'kitchen', 'Kok', null, '593712');
        [$device] = $this->pairedDevice($this->login('eigenaar@example.test'), $o['location'], 'pos');
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $cook, 'pin' => '593712']);
        self::assertSame(401, $device->status());
    }

    public function testRevokedDeviceAndDisabledStaffLoseAccess(): void
    {
        $o = $this->bootstrapOrganization();
        $waiter = $this->createUser($o['org'], $o['location'], 'waiter', 'Kelner', null, '4826');
        $owner = $this->login('eigenaar@example.test');
        [$device, $deviceId] = $this->pairedDevice($owner, $o['location']);
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $waiter, 'pin' => '4826']);

        $owner->json('POST', "/api/v1/users/$waiter/disable");
        self::assertNull($device->json('GET', '/api/v1/device/staff')['data']['staff'], 'Uitgeschakelde medewerker meteen afgemeld');

        $owner->json('POST', "/api/v1/devices/$deviceId/revoke");
        self::assertSame(200, $owner->status());
        $device->json('GET', '/api/v1/device');
        self::assertSame(401, $device->status());

        $new = $owner->json('POST', "/api/v1/devices/$deviceId/pairing-code")['data'];
        $device->json('POST', '/api/v1/device/pair', ['code' => $new['pairing_code']]);
        self::assertSame(200, $device->status(), 'Opnieuw koppelen na intrekken');
    }

    public function testDeviceManagementRequiresPermissionPerLocation(): void
    {
        $a = $this->bootstrapOrganization('Zaak A', 'a@example.test');
        $b = $this->bootstrapOrganization('Zaak B', 'b@example.test');
        $ownerA = $this->login('a@example.test');
        $ownerA->json('POST', '/api/v1/devices', ['location_id' => $b['location'], 'name' => 'X', 'type' => 'pos']);
        self::assertSame(422, $ownerA->status(), 'Vestiging van andere organisatie');

        [, $deviceB] = $this->pairedDevice($this->login('b@example.test'), $b['location']);
        $ownerA->json('POST', "/api/v1/devices/$deviceB/revoke");
        self::assertSame(404, $ownerA->status());
        self::assertSame([], $ownerA->json('GET', '/api/v1/devices')['data']['devices']);
    }
}
