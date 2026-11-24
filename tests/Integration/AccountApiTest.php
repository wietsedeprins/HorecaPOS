<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * Sprint 10: wachtwoord vergeten (eenmalige link per e-mail) en zelf aanmelden met e-mailbevestiging.
 */
final class AccountApiTest extends ApiTestCase
{
    private function linkToken(string $param): string
    {
        $body = end($this->mailer->sent)['body'];
        self::assertMatchesRegularExpression('#[?&]' . $param . '=([A-Za-z0-9_-]{20,})#', $body);
        preg_match('#[?&]' . $param . '=([A-Za-z0-9_-]{20,})#', $body, $m);

        return $m[1];
    }

    public function testForgotPasswordNeverRevealsAccountsAndResetsOnce(): void
    {
        $this->appConfig = ['app.url' => 'https://pos.example.test'];
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $guest = $this->client('198.51.100.77');

        // Onbekend en bekend adres: hetzelfde antwoord; alleen het bekende krijgt een e-mail.
        $unknown = $guest->json('POST', '/api/v1/auth/password/forgot', ['email' => 'niemand@example.test'])['data']['message'];
        self::assertSame(200, $guest->status());
        self::assertSame([], $this->mailer->sent);
        $known = $guest->json('POST', '/api/v1/auth/password/forgot', ['email' => 'Eigenaar@Example.test'])['data']['message'];
        self::assertSame($unknown, $known);
        self::assertCount(1, $this->mailer->sent);
        self::assertSame('eigenaar@example.test', $this->mailer->sent[0]['to']);
        self::assertStringContainsString('https://pos.example.test/beheer?herstel=', $this->mailer->sent[0]['body']);
        $token = $this->linkToken('herstel');
        self::assertStringNotContainsString($token, (string) json_encode($this->db->query('SELECT * FROM POS_email_tokens')->fetchAll()), 'Alleen de hash in de database');
        self::assertSame('sent', $this->db->query('SELECT status FROM POS_mail_outbox')->fetchColumn());

        self::assertTrue($guest->json('GET', '/api/v1/auth/password/reset?token=' . $token)['data']['valid']);
        $guest->json('POST', '/api/v1/auth/password/reset', ['token' => $token, 'password' => 'kort']);
        self::assertSame(422, $guest->status());
        $guest->json('POST', '/api/v1/auth/password/reset', ['token' => $token, 'password' => 'Een-Nieuw-Wachtwoord-42']);
        self::assertSame(200, $guest->status());
        self::assertContains('auth.password.reset', $this->auditActions($o['org']));

        // Eenmalig; oude sessies vervallen; het oude wachtwoord werkt niet meer, het nieuwe wel.
        $guest->json('POST', '/api/v1/auth/password/reset', ['token' => $token, 'password' => 'Nog-Een-Wachtwoord-42']);
        self::assertSame(410, $guest->status());
        $owner->json('GET', '/api/v1/auth/me');
        self::assertSame(401, $owner->status());
        $c = $this->client('198.51.100.78');
        $c->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => self::PASSWORD]);
        self::assertSame(401, $c->status());
        $c->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => 'Een-Nieuw-Wachtwoord-42']);
        self::assertSame(200, $c->status(), 'Daarna nog tweestapsverificatie');

        // Verlopen na een uur.
        $guest->json('POST', '/api/v1/auth/password/forgot', ['email' => 'eigenaar@example.test']);
        $token2 = $this->linkToken('herstel');
        $this->clock->advance(3601);
        self::assertFalse($guest->json('GET', '/api/v1/auth/password/reset?token=' . $token2)['data']['valid']);
        $guest->forgetCsrf();
        $guest->json('POST', '/api/v1/auth/password/reset', ['token' => $token2, 'password' => 'Nog-Een-Wachtwoord-42']);
        self::assertSame(410, $guest->status());

        // Personeel zonder wachtwoord (alleen PIN) krijgt geen link; per e-mailadres max. 3 per uur.
        $this->createUser($o['org'], $o['location'], 'waiter', 'Kelner', 'kelner@example.test', '4826');
        $sent = count($this->mailer->sent);
        $guest->json('POST', '/api/v1/auth/password/forgot', ['email' => 'kelner@example.test']);
        self::assertCount($sent, $this->mailer->sent);
        for ($i = 0; $i < 4; $i++) {
            $guest->json('POST', '/api/v1/auth/password/forgot', ['email' => 'eigenaar@example.test']);
        }
        self::assertCount($sent + 3, $this->mailer->sent);
    }

    public function testMailFailureIsQueuedAndRetried(): void
    {
        $this->bootstrapOrganization();
        $this->mailer->fail = true;
        $this->client('198.51.100.79')->json('POST', '/api/v1/auth/password/forgot', ['email' => 'eigenaar@example.test']);
        self::assertSame(['queued', 1], array_values(array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->db->query('SELECT status, attempts FROM POS_mail_outbox')->fetch(\PDO::FETCH_NUM))));
        $this->mailer->fail = false;
        $queue = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Services\Mail\MailQueue::class);
        self::assertSame(1, $queue->flush());
        self::assertSame('sent', $this->db->query('SELECT status FROM POS_mail_outbox')->fetchColumn());
    }

    public function testSignupIsClosedByDefault(): void
    {
        $c = $this->client('198.51.100.80');
        self::assertFalse($c->json('GET', '/api/v1/signup')['data']['enabled']);
        $c->json('POST', '/api/v1/signup', ['organization_name' => 'VC Test', 'display_name' => 'An', 'email' => 'an@example.test', 'password' => 'Lang-Genoeg-Wachtwoord', 'accept_terms' => true]);
        self::assertSame(404, $c->status());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_email_tokens')->fetchColumn());
    }

    public function testSignupWithEmailConfirmationCreatesTrialOrganization(): void
    {
        $this->appConfig = ['saas.signup_enabled' => true, 'app.url' => 'https://app.example.test'];
        $this->bootstrapOrganization();
        $c = $this->client('198.51.100.81');
        $info = $c->json('GET', '/api/v1/signup')['data'];
        self::assertSame([true, 15, 2000], [$info['enabled'], $info['trial_days'], $info['price_cents']]);

        $data = ['organization_name' => 'Supportersclub Wit-Zwart', 'display_name' => 'An', 'email' => 'An@Example.test', 'password' => 'Lang-Genoeg-Wachtwoord', 'sample_catalog' => true];
        $c->json('POST', '/api/v1/signup', $data);
        self::assertSame(422, $c->status(), 'Voorwaarden niet aanvaard');
        $c->json('POST', '/api/v1/signup', ['password' => 'kort', 'accept_terms' => true] + $data);
        self::assertSame(422, $c->status());

        // Valstrik voor bots: zelfde antwoord, geen e-mail.
        $c->json('POST', '/api/v1/signup', ['website' => 'http://spam.example', 'accept_terms' => true] + $data);
        self::assertSame(202, $c->status());
        self::assertSame([], $this->mailer->sent);
        // Bestaand adres: zelfde antwoord, maar een e-mail "je hebt al een account" (geen link).
        $c->json('POST', '/api/v1/signup', ['email' => 'eigenaar@example.test', 'accept_terms' => true] + $data);
        self::assertSame(202, $c->status());
        self::assertSame('HorecaPOS: je hebt al een account', $this->mailer->sent[0]['subject']);

        $c->json('POST', '/api/v1/signup', ['accept_terms' => true] + $data);
        self::assertSame(202, $c->status());
        self::assertSame(['an@example.test', 'HorecaPOS: bevestig je aanmelding'], [$this->mailer->sent[1]['to'], $this->mailer->sent[1]['subject']]);
        $token = $this->linkToken('bevestig');
        self::assertStringContainsString('https://app.example.test/aanmelden?bevestig=', $this->mailer->sent[1]['body']);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_organizations')->fetchColumn(), 'Nog geen organisatie vóór de bevestiging');
        self::assertStringNotContainsString('Lang-Genoeg', (string) $this->db->query('SELECT payload FROM POS_email_tokens WHERE purpose = "signup"')->fetchColumn());

        $r = $c->json('POST', '/api/v1/signup/confirm', ['token' => $token])['data'];
        self::assertSame(201, $c->status(), $c->last->content());
        self::assertSame(['Supportersclub Wit-Zwart', 'an@example.test'], [$r['organization'], $r['email']]);
        $org = (int) $this->db->query("SELECT id FROM POS_organizations WHERE name = 'Supportersclub Wit-Zwart'")->fetchColumn();
        self::assertSame(['2026-11-26 12:00:00.000', 0], array_values($this->db->query('SELECT trial_ends_at, complimentary FROM POS_subscriptions WHERE organization_id = ?', [$org])->fetch(\PDO::FETCH_NUM)), '15 dagen proef');
        self::assertSame('exempt', $this->db->query('SELECT vat_regime FROM POS_organizations WHERE id = ?', [$org])->fetchColumn());
        self::assertSame(7, (int) $this->db->query('SELECT COUNT(*) FROM POS_products WHERE organization_id = ?', [$org])->fetchColumn(), 'Voorbeeldcatalogus');
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_products WHERE organization_id = ? AND is_token_card = 1', [$org])->fetchColumn());
        self::assertContains('organization.signed_up', $this->auditActions($org));
        $welcome = end($this->mailer->sent);
        self::assertSame(['an@example.test', 'Welkom bij HorecaPOS'], [$welcome['to'], $welcome['subject']]);
        self::assertStringContainsString('https://app.example.test/help/eerste-stappen', $welcome['body']);

        // Eenmalig; de eigenaar kan zich aanmelden (daarna tweestapsverificatie instellen).
        $c->json('POST', '/api/v1/signup/confirm', ['token' => $token]);
        self::assertSame(410, $c->status());
        $l = $this->client('198.51.100.82');
        $next = $l->json('POST', '/api/v1/auth/login', ['email' => 'an@example.test', 'password' => 'Lang-Genoeg-Wachtwoord'])['data']['next'];
        self::assertSame('mfa_enrollment_required', $next);
    }
}
