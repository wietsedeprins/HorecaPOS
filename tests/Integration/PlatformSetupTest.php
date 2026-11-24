<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * Sprint 12b: eerste platformbeheerder via /platform/setup (zonder PHP op de eigen computer).
 * Alleen met PLATFORM_SETUP_TOKEN (min. 32 tekens) en zolang er geen platformbeheerder is.
 */
final class PlatformSetupTest extends ApiTestCase
{
    private const TOKEN = 'een-lang-geheim-token-van-minstens-32-tekens';

    /** @return array<string, string> */
    private function form(array $over = []): array
    {
        return $over + ['setup_token' => self::TOKEN, 'display_name' => 'Wiet', 'email' => 'Wiet@Example.test', 'password' => 'Platform-Wachtwoord-123'];
    }

    public function testClosedWithoutTokenOrWithShortToken(): void
    {
        $c = $this->client('198.51.100.120');
        $c->json('GET', '/platform/setup');
        self::assertSame(404, $c->status(), 'Zonder token bestaat de pagina niet');
        $c->json('POST', '/api/v1/platform/setup', $this->form());
        self::assertSame(404, $c->status());

        $this->appConfig = ['setup.platform_token' => 'te-kort'];
        $c = $this->client('198.51.100.121');
        $c->json('GET', '/platform/setup');
        self::assertSame(404, $c->status(), 'Token korter dan 32 tekens telt niet');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_platform_users')->fetchColumn());
    }

    public function testCreatesFirstPlatformUserOnceThenClosesAndRequiresMfa(): void
    {
        $this->appConfig = ['setup.platform_token' => self::TOKEN];
        $c = $this->client('198.51.100.122');
        $c->json('GET', '/platform/setup');
        self::assertSame(200, $c->status());
        self::assertStringContainsString('PLATFORM_SETUP_TOKEN', $c->last->content());
        self::assertSame('no-store', $c->last->header('cache-control'));

        $c->json('POST', '/api/v1/platform/setup', $this->form(['password' => 'kort']));
        self::assertSame(422, $c->status());
        $c->json('POST', '/api/v1/platform/setup', $this->form());
        self::assertSame(201, $c->status(), $c->last->content());
        $row = $this->db->query('SELECT email, display_name, password_hash, mfa_confirmed_at FROM POS_platform_users')->fetch(\PDO::FETCH_NUM);
        self::assertSame(['wiet@example.test', 'Wiet', null], [$row[0], $row[1], $row[3]]);
        self::assertStringNotContainsString('Platform-Wachtwoord-123', (string) $row[2], 'Alleen een hash');
        self::assertContains('platform.setup', $this->db->query('SELECT action FROM POS_platform_audit')->fetchAll(\PDO::FETCH_COLUMN));

        // Daarna definitief dicht, ook met het token nog in .env.
        $c->json('GET', '/platform/setup');
        self::assertSame(404, $c->status());
        $c2 = $this->client('198.51.100.123');
        $c2->json('POST', '/api/v1/platform/setup', $this->form(['email' => 'tweede@example.test']));
        self::assertSame(404, $c2->status());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_platform_users')->fetchColumn());

        // Aanmelden op /platform: eerst tweestapsverificatie instellen.
        $l = $this->client('198.51.100.124');
        self::assertSame('mfa_enroll', $l->json('POST', '/api/v1/platform/login', ['email' => 'wiet@example.test', 'password' => 'Platform-Wachtwoord-123'])['data']['next']);
        $l->json('GET', '/api/v1/platform/organizations');
        self::assertSame(401, $l->status());
    }

    public function testWrongTokenIsRateLimitedAndLogged(): void
    {
        $this->appConfig = ['setup.platform_token' => self::TOKEN];
        $c = $this->client('198.51.100.125');
        for ($i = 0; $i < 5; $i++) {
            $body = $c->json('POST', '/api/v1/platform/setup', $this->form(['setup_token' => str_repeat('f', 44)]));
            self::assertSame(422, $c->status());
            self::assertArrayHasKey('setup_token', $body['error']['fields']);
        }
        $c->json('POST', '/api/v1/platform/setup', $this->form());
        self::assertSame(429, $c->status(), 'Na 5 foute pogingen geblokkeerd, ook met het juiste token');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_platform_users')->fetchColumn());
        self::assertSame(5, (int) $this->db->query("SELECT COUNT(*) FROM POS_platform_audit WHERE action = 'platform.setup_failed'")->fetchColumn());
        // Een ander IP-adres kan wel (de blokkade is per adres).
        $d = $this->client('198.51.100.126');
        $d->json('POST', '/api/v1/platform/setup', $this->form());
        self::assertSame(201, $d->status());
    }

    public function testClosedWhenAPlatformUserAlreadyExists(): void
    {
        $this->appConfig = ['setup.platform_token' => self::TOKEN];
        $this->db->query('INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES (?, ?, ?)', ['al@example.test', 'Al', 'x']);
        $c = $this->client('198.51.100.127');
        $c->json('GET', '/platform/setup');
        self::assertSame(404, $c->status());
    }
}
