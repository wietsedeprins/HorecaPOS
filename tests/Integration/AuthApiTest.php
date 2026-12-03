<?php

declare(strict_types=1);

namespace Tests\Integration;

final class AuthApiTest extends ApiTestCase
{
    public function testOwnerLogsInAndSeesOwnPermissions(): void
    {
        $o = $this->bootstrapOrganization();
        $client = $this->login('eigenaar@example.test');
        self::assertSame(200, $client->status());
        self::assertGreaterThan(1, $client->session->generation(), 'Sessie-ID vernieuwd na login');

        $me = $client->json('GET', '/api/v1/auth/me')['data'];
        self::assertSame($o['owner'], $me['user']['id']);
        self::assertSame('Café De Hoek', $me['organization']['name']);
        self::assertSame('owner', $me['locations'][0]['role']['code']);
        self::assertContains('users.manage', $me['locations'][0]['permissions']);
        self::assertContains('auth.login.succeeded', $this->auditActions($o['org']));
    }

    public function testEmailIsCaseInsensitive(): void
    {
        $this->bootstrapOrganization();
        self::assertSame(200, $this->login('EIGENAAR@Example.TEST')->status());
    }

    public function testWrongPasswordAndUnknownEmailGiveSameAnswer(): void
    {
        $o = $this->bootstrapOrganization();
        $wrong = $this->login('eigenaar@example.test', 'fout-wachtwoord-123');
        $unknown = $this->login('niemand@example.test', 'fout-wachtwoord-123');

        self::assertSame(401, $wrong->status());
        self::assertSame(401, $unknown->status());
        self::assertSame($wrong->last->content(), $unknown->last->content());
        self::assertContains('auth.login.failed', $this->auditActions($o['org']));
    }

    public function testLoginRequiresCsrfToken(): void
    {
        $this->bootstrapOrganization();
        $client = $this->client();
        $body = $client->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => self::PASSWORD], false);
        self::assertSame(419, $client->status());
        self::assertSame('csrf_token_mismatch', $body['error']['code']);
    }

    public function testFiveFailuresLockTheAccountForFifteenMinutes(): void
    {
        $o = $this->bootstrapOrganization();
        for ($i = 0; $i < 5; $i++) {
            $this->login('eigenaar@example.test', 'fout-' . $i . '-wachtwoord');
        }
        $locked = $this->login('eigenaar@example.test'); // juist wachtwoord, maar geblokkeerd
        self::assertSame(429, $locked->status());
        self::assertNotNull($locked->last->header('Retry-After'));
        self::assertContains('auth.login.locked', $this->auditActions($o['org']));

        $this->clock->advance(901);
        self::assertSame(200, $this->login('eigenaar@example.test')->status());
    }

    public function testThrottleTableStoresNoReadableEmailOrIp(): void
    {
        $this->bootstrapOrganization();
        $this->login('eigenaar@example.test', 'fout-wachtwoord-xx', '203.0.113.77');
        $rows = json_encode($this->db->query('SELECT * FROM POS_auth_throttle')->fetchAll());
        self::assertStringNotContainsString('eigenaar', (string) $rows);
        self::assertStringNotContainsString('203.0.113.77', (string) $rows);
    }

    public function testStaffWithoutBackofficeAccessIsRefused(): void
    {
        $o = $this->bootstrapOrganization();
        $this->createUser($o['org'], $o['location'], 'waiter', 'Kelner', 'kelner@example.test', null, true);
        $client = $this->login('kelner@example.test');
        self::assertSame(403, $client->status());
        self::assertContains('auth.login.denied', $this->auditActions($o['org']));
    }

    public function testDisablingAUserEndsTheirExistingSession(): void
    {
        $o = $this->bootstrapOrganization();
        $managerId = $this->createUser($o['org'], $o['location'], 'manager', 'Manager', 'manager@example.test', null, true);
        $manager = $this->login('manager@example.test');
        $manager->json('GET', '/api/v1/auth/me');
        self::assertSame(200, $manager->status());

        $owner = $this->login('eigenaar@example.test');
        $owner->json('POST', "/api/v1/users/$managerId/disable");
        self::assertSame(200, $owner->status());

        $manager->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $manager->status());
    }

    public function testOwnPasswordChangeKeepsOwnSessionButEndsOthers(): void
    {
        $this->bootstrapOrganization();
        $phone = $this->login('eigenaar@example.test');
        $laptop = $this->login('eigenaar@example.test');

        $laptop->json('PUT', '/api/v1/auth/password', ['current_password' => self::PASSWORD, 'new_password' => 'Nieuw-Wachtwoord-2026']);
        self::assertSame(200, $laptop->status());

        $laptop->json('GET', '/api/v1/auth/me');
        self::assertSame(200, $laptop->status(), 'Eigen sessie blijft geldig');
        $phone->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $phone->status(), 'Andere sessies vervallen');
        self::assertSame(200, $this->login('eigenaar@example.test', 'Nieuw-Wachtwoord-2026')->status());
    }

    public function testWrongCurrentPasswordIsRejected(): void
    {
        $this->bootstrapOrganization();
        $client = $this->login('eigenaar@example.test');
        $body = $client->json('PUT', '/api/v1/auth/password', ['current_password' => 'fout', 'new_password' => 'Nieuw-Wachtwoord-2026']);
        self::assertSame(422, $client->status());
        self::assertArrayHasKey('current_password', $body['error']['fields']);
    }

    public function testLogout(): void
    {
        $o = $this->bootstrapOrganization();
        $client = $this->login('eigenaar@example.test');
        $client->json('POST', '/api/v1/auth/logout');
        self::assertSame(200, $client->status());
        $client->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $client->status());
        self::assertContains('auth.logout', $this->auditActions($o['org']));
    }

    public function testSuspendedOrganizationLosesAccess(): void
    {
        $o = $this->bootstrapOrganization();
        $client = $this->login('eigenaar@example.test');
        $this->db->query("UPDATE POS_organizations SET status = 'suspended' WHERE id = ?", [$o['org']]);
        $client->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $client->status());
        self::assertSame(401, $this->login('eigenaar@example.test')->status());
    }

    public function testSessionExpiresAfterIdleTimeout(): void
    {
        $this->bootstrapOrganization();
        $client = $this->login('eigenaar@example.test');
        // Het scherm krijgt de sessietijden mee, zodat Beheer zichzelf afmeldt (geen oude gegevens).
        $this->clock->advance(600);
        self::assertSame(['idle_seconds' => 1800, 'expires_in' => 43200 - 600], $client->json('GET', '/api/v1/auth/me')['data']['session']);
        $this->clock->advance(1801);
        $client->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $client->status());
        self::assertSame('unauthenticated', json_decode((string) $client->last->content(), true)['error']['code'], 'Beheer herkent hieraan een verlopen sessie');
    }

    public function testUnauthenticatedApiCallsAreRefused(): void
    {
        foreach (['/api/v1/auth/me', '/api/v1/users', '/api/v1/devices', '/api/v1/roles', '/api/v1/audit', '/api/v1/locations'] as $path) {
            $client = $this->client();
            $client->json('GET', $path);
            self::assertSame(401, $client->status(), $path);
        }
    }
}
