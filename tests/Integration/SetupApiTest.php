<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Application;
use App\Core\Session\ArraySessionStore;
use App\Core\Session\SessionStore;
use Tests\Support\TestClient;

final class SetupApiTest extends ApiTestCase
{
    private const TOKEN = 'a3f1c9e07b2d4c58a6e1f0d9b8c7a6e5d4c3b2a1f0e9d8c7b6a5f4e3d2c1b0a9';

    private ?string $token = self::TOKEN;

    protected function app(SessionStore $session): Application
    {
        $app = parent::app($session);
        $app->container()->get(\App\Core\Config::class)->set('setup.token', $this->token ?? '');

        return $app;
    }

    private function setupClient(string $ip = '198.51.100.20'): TestClient
    {
        return new TestClient(fn (ArraySessionStore $s): Application => $this->app($s), $ip);
    }

    /** @return array<string, string> */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'setup_token' => self::TOKEN,
            'organization_name' => 'Café De Hoek',
            'location_name' => 'Café De Hoek',
            'display_name' => 'Zoë',
            'email' => 'Eigenaar@Example.test',
            'password' => 'Correct-Horse-Battery-9',
        ];
    }

    public function testSetupCreatesOrganizationOnceAndOwnerCanLogIn(): void
    {
        $client = $this->setupClient();
        $client->json('GET', '/setup');
        self::assertSame(200, $client->status());

        $client->json('POST', '/api/v1/setup', $this->form());
        self::assertSame(201, $client->status());

        $org = (int) $this->db->query('SELECT id FROM POS_organizations')->fetchColumn();
        self::assertSame(['owner', 'manager', 'waiter', 'bar', 'kitchen'], array_column((new \App\Modules\Access\AccessRepository($this->db))->listRoles($org), 'code'));
        self::assertContains('organization.bootstrapped', $this->auditActions($org));
        $me = $this->login('eigenaar@example.test')->json('GET', '/api/v1/auth/me');
        self::assertSame('owner', $me['data']['locations'][0]['role']['code']);
        self::assertSame('Café De Hoek', $me['data']['organization']['name']);

        // Daarna definitief weg, ook met geldig token.
        $again = $this->setupClient('198.51.100.21');
        $again->json('GET', '/setup');
        self::assertSame(404, $again->status());
        $again->json('POST', '/api/v1/setup', $this->form(['email' => 'tweede@example.test']));
        self::assertSame(404, $again->status());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_organizations')->fetchColumn());
    }

    public function testUnavailableWithoutOrWithShortToken(): void
    {
        foreach ([null, 'kort-token'] as $token) {
            $this->token = $token;
            $client = $this->setupClient();
            $client->json('GET', '/setup');
            self::assertSame(404, $client->status());
            $client->json('POST', '/api/v1/setup', $this->form(['setup_token' => (string) $token]));
            self::assertSame(404, $client->status());
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_organizations')->fetchColumn());
    }

    public function testWrongTokenIsRejectedAndThrottled(): void
    {
        $client = $this->setupClient('203.0.113.40');
        for ($i = 0; $i < 5; $i++) {
            $body = $client->json('POST', '/api/v1/setup', $this->form(['setup_token' => str_repeat('f', 64)]));
            self::assertSame(422, $client->status());
            self::assertArrayHasKey('setup_token', $body['error']['fields']);
        }
        $client->json('POST', '/api/v1/setup', $this->form());
        self::assertSame(429, $client->status(), 'Ook het juiste token is tijdelijk geblokkeerd');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_organizations')->fetchColumn());
    }

    public function testRequiresCsrfAndStrongPassword(): void
    {
        $client = $this->setupClient();
        $client->json('POST', '/api/v1/setup', $this->form(), false);
        self::assertSame(419, $client->status());
        $client->json('POST', '/api/v1/setup', $this->form(['password' => 'kort']));
        self::assertSame(422, $client->status());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_organizations')->fetchColumn());
    }

    public function testNoSecretsInLogsOrAudit(): void
    {
        $client = $this->setupClient();
        $client->json('POST', '/api/v1/setup', $this->form(['setup_token' => str_repeat('e', 64)]));
        $client->json('POST', '/api/v1/setup', $this->form());
        $dump = json_encode($this->db->query('SELECT * FROM POS_audit_log')->fetchAll()) . $this->logContents();
        foreach ([self::TOKEN, 'Correct-Horse-Battery-9', str_repeat('e', 64)] as $secret) {
            self::assertStringNotContainsString($secret, (string) $dump);
        }
    }
}
