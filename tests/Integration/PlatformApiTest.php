<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Security\Base32;
use App\Services\Security\PasswordHasher;
use App\Services\Security\Totp;
use Tests\Support\TestClient;

/**
 * Sprint 10 (N8): platformbeheer met eigen accounts en verplichte tweestapsverificatie, zonder
 * toegang tot kassagegevens, behalve met tijdelijke toestemming (24 uur) van de vereniging.
 */
final class PlatformApiTest extends ApiTestCase
{
    private const PW = 'Platform-Wachtwoord-123';

    private function platformUser(): void
    {
        $this->db->query('INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES (?, ?, ?)', ['wiet@example.test', 'Wiet', (new PasswordHasher())->hash(self::PW)]);
    }

    private function platformLogin(): TestClient
    {
        $c = $this->client('198.51.100.90');
        $next = $c->json('POST', '/api/v1/platform/login', ['email' => 'wiet@example.test', 'password' => self::PW])['data']['next'];
        if ($next === 'mfa_enroll') {
            $secret = Base32::decode(str_replace(' ', '', $c->json('POST', '/api/v1/platform/mfa/enroll')['data']['secret']));
            $this->db->query('UPDATE POS_platform_users SET mfa_last_step = NULL');
            $c->json('POST', '/api/v1/platform/mfa/verify', ['code' => Totp::code((string) $secret, Totp::step($this->clock->now()->getTimestamp()))]);
            $this->platformSecret = (string) $secret;
        } else {
            $this->clock->advance(30);
            $c->json('POST', '/api/v1/platform/mfa/verify', ['code' => Totp::code($this->platformSecret, Totp::step($this->clock->now()->getTimestamp()))]);
        }
        self::assertSame(200, $c->status(), $c->last->content());

        return $c;
    }

    private string $platformSecret = '';

    public function testPlatformLoginRequiresMfaAndIsSeparateFromOrganizations(): void
    {
        $o = $this->bootstrapOrganization();
        $this->platformUser();
        $c = $this->client('198.51.100.91');
        $c->json('POST', '/api/v1/platform/login', ['email' => 'wiet@example.test', 'password' => 'fout-wachtwoord-123']);
        self::assertSame(401, $c->status());
        self::assertSame('mfa_enroll', $c->json('POST', '/api/v1/platform/login', ['email' => 'wiet@example.test', 'password' => self::PW])['data']['next']);
        $c->json('GET', '/api/v1/platform/organizations');
        self::assertSame(401, $c->status(), 'Zonder tweestapsverificatie geen toegang');
        $c->json('POST', '/api/v1/platform/mfa/verify', ['code' => '000000']);
        self::assertContains($c->status(), [401, 409]);

        $p = $this->platformLogin();
        self::assertSame('wiet@example.test', $p->json('GET', '/api/v1/platform/me')['data']['user']['email']);
        self::assertNotNull($this->db->query('SELECT mfa_confirmed_at FROM POS_platform_users')->fetchColumn());
        self::assertStringNotContainsString($this->platformSecret, (string) $this->db->query('SELECT mfa_secret_encrypted FROM POS_platform_users')->fetchColumn());

        // Gescheiden werelden: de platformsessie geeft geen toegang tot beheer, een eigenaar geen toegang tot het platform.
        $p->json('GET', '/api/v1/catalog/admin');
        self::assertSame(401, $p->status());
        $owner = $this->login('eigenaar@example.test');
        $owner->json('GET', '/api/v1/platform/organizations');
        self::assertSame(401, $owner->status());

        // Tweede aanmelding: code vragen (geen nieuwe QR); na 30 min zonder activiteit afgemeld.
        $p2 = $this->platformLogin();
        $this->clock->advance(1801);
        $p2->json('GET', '/api/v1/platform/organizations');
        self::assertSame(401, $p2->status());
        self::assertContains('platform.login', $this->db->query('SELECT action FROM POS_platform_audit')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertGreaterThan(0, $o['org']);
    }

    public function testOverviewActionsAndSupportAccessOnlyWithConsent(): void
    {
        $o = $this->bootstrapOrganization('VC De Hoek');
        $this->platformUser();
        $p = $this->platformLogin();

        $orgs = $p->json('GET', '/api/v1/platform/organizations')['data']['organizations'];
        self::assertSame(['VC De Hoek', 'free', 0, 1, null], [$orgs[0]['name'], $orgs[0]['subscription'], $orgs[0]['devices'], $orgs[0]['users'], $orgs[0]['support_until']]);
        self::assertArrayNotHasKey('tickets', $orgs[0], 'Geen kassagegevens in het overzicht');

        // Gratis uit → proef verlengen → blokkeren (alleen lezen voor de vereniging) → deblokkeren.
        $p->json('POST', '/api/v1/platform/organizations/' . $o['org'] . '/complimentary', ['on' => false]);
        self::assertSame(200, $p->status(), $p->last->content());
        $this->db->query("UPDATE POS_subscriptions SET trial_ends_at = '2026-11-11 12:00:00'"); // opstart-SQL gebruikt de klok van de database
        $p->json('POST', '/api/v1/platform/organizations/' . $o['org'] . '/extend-trial', ['days' => 30]);
        self::assertSame('2026-12-11', substr((string) $this->db->query('SELECT trial_ends_at FROM POS_subscriptions')->fetchColumn(), 0, 10));
        $p->json('POST', '/api/v1/platform/organizations/' . $o['org'] . '/extend-trial', ['days' => 365]);
        self::assertSame(422, $p->status());
        $p->json('POST', '/api/v1/platform/organizations/' . $o['org'] . '/block', ['reason' => 'Misbruik (test)']);
        $owner = $this->login('eigenaar@example.test');
        $owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken']);
        self::assertSame(402, $owner->status());
        $p->json('POST', '/api/v1/platform/organizations/' . $o['org'] . '/unblock');
        $owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken']);
        self::assertSame(201, $owner->status());
        self::assertContains('platform.block', $this->auditActions($o['org']), 'Ook zichtbaar voor de vereniging');

        // Ondersteuning: zonder toestemming geweigerd (en gelogd).
        $p->json('GET', '/api/v1/platform/organizations/' . $o['org'] . '/support');
        self::assertSame(403, $p->status());

        // De eigenaar geeft 24 uur toegang; een manager mag dat niet.
        $this->createUser($o['org'], $o['location'], 'manager', 'Mia', 'mia@example.test', '593712', true);
        $mia = $this->login('mia@example.test');
        $mia->json('POST', '/api/v1/support', ['reason' => 'Printer']);
        self::assertSame(403, $mia->status());
        $g = $owner->json('POST', '/api/v1/support', ['reason' => 'Printer drukt niet'])['data']['grant'];
        self::assertSame(201, $owner->status());
        self::assertSame('2026-11-12', substr((string) $g['expires_at'], 0, 10));
        $s = $p->json('GET', '/api/v1/platform/organizations/' . $o['org'] . '/support')['data'];
        self::assertSame(200, $p->status());
        self::assertSame(['grant', 'devices', 'printers', 'z_reports', 'audit'], array_keys($s));
        self::assertContains('support.viewed', $this->auditActions($o['org']), 'De vereniging ziet dat er gekeken werd');

        // Intrekken → geen toegang meer; opnieuw geven → na 24 uur vanzelf weg.
        $owner->json('DELETE', '/api/v1/support');
        $p->json('GET', '/api/v1/platform/organizations/' . $o['org'] . '/support');
        self::assertSame(403, $p->status());
        $owner->json('POST', '/api/v1/support', []);
        $this->clock->advance(24 * 3600 + 1);
        $p = $this->platformLogin();
        $p->json('GET', '/api/v1/platform/organizations/' . $o['org'] . '/support');
        self::assertSame(403, $p->status());
        $actions = $this->db->query('SELECT action FROM POS_platform_audit')->fetchAll(\PDO::FETCH_COLUMN);
        foreach (['platform.complimentary', 'platform.extend-trial', 'platform.block', 'platform.unblock', 'platform.support_denied', 'platform.support_viewed'] as $a) {
            self::assertContains($a, $actions, $a);
        }
    }

    public function testDeleteOnlyAfterCancellationAndRetentionAndOnlyThatOrganization(): void
    {
        $a = $this->bootstrapOrganization('VC Weg', 'weg@example.test');
        $b = $this->bootstrapOrganization('VC Blijft', 'blijft@example.test');
        $this->login('weg@example.test'); // MFA, sessies, audit: zoveel mogelijk rijen
        $this->createUser($a['org'], $a['location'], 'manager', 'Mia', 'mia@example.test', '593712', true);
        $this->platformUser();
        $p = $this->platformLogin();
        $url = '/api/v1/platform/organizations/' . $a['org'] . '/delete';

        $p->json('POST', $url, ['confirm' => 'VC Weg']);
        self::assertSame(409, $p->status(), 'Gratis organisatie');
        $this->db->query("UPDATE POS_subscriptions SET complimentary = 0, paid_until = '2026-11-30 12:00:00', cancelled_at = '2026-11-11 12:00:00', delete_after = '2027-02-28 12:00:00' WHERE organization_id = ?", [$a['org']]);
        $p->json('POST', $url, ['confirm' => 'VC Weg']);
        self::assertStringContainsString('bewaartermijn', $p->last->content());
        self::assertFalse($p->json('GET', '/api/v1/platform/organizations')['data']['organizations'][0]['deletable']);

        $this->clock->advance(110 * 86400);
        $p = $this->platformLogin();
        self::assertTrue($p->json('GET', '/api/v1/platform/organizations')['data']['organizations'][0]['deletable']);
        $p->json('POST', $url, ['confirm' => 'VC weg']);
        self::assertSame('confirm_required', json_decode($p->last->content(), true)['error']['code']);
        $p->json('POST', $url, ['confirm' => 'VC Weg']);
        self::assertSame(200, $p->status(), $p->last->content());

        foreach ($this->db->query("SELECT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'organization_id' AND table_name <> 'POS_platform_audit'")->fetchAll(\PDO::FETCH_COLUMN) as $t) {
            self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM $t WHERE organization_id = ?", [$a['org']])->fetchColumn(), $t);
        }
        self::assertSame(['VC Blijft'], $this->db->query('SELECT name FROM POS_organizations')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertGreaterThan(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_users WHERE organization_id = ?', [$b['org']])->fetchColumn());
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM POS_platform_audit WHERE action = 'platform.deleted' AND organization_id = ?", [$a['org']])->fetchColumn(), 'Spoor in het platformlog');
        $other = $this->login('blijft@example.test');
        $other->json('GET', '/api/v1/auth/me');
        self::assertSame(200, $other->status(), 'De andere vereniging werkt gewoon verder');
    }

    public function testLaunchChecklistOnlyReportsAndNeverSwitchesOn(): void
    {
        $this->platformUser();
        $p = $this->platformLogin();
        $d = $p->json('GET', '/api/v1/platform/launch')['data'];
        self::assertSame(['seller', 'legal', 'mollie', 'mail', 'https', 'tasks', 'backup_auto', 'backup'], array_column($d['checks'], 'key'));
        self::assertFalse($d['ready']);
        self::assertSame([false, false], [$d['signup_enabled'], $d['site_public']]);
        $byKey = array_column($d['checks'], null, 'key');
        self::assertFalse($byKey['legal']['ok'], 'De juridische teksten zijn nog concept');
        self::assertStringContainsString('voorwaarden', $byKey['legal']['help']);

        // Testmail en back-up bevestigen: die punten worden groen.
        $d = $p->json('POST', '/api/v1/platform/launch/test-mail')['data'];
        self::assertSame(['wiet@example.test', 'HorecaPOS: testmail van platformbeheer'], [end($this->mailer->sent)['to'], end($this->mailer->sent)['subject']]);
        self::assertTrue(array_column($d['checks'], 'ok', 'key')['mail']);
        $d = $p->json('POST', '/api/v1/platform/launch/backup')['data'];
        self::assertTrue(array_column($d['checks'], 'ok', 'key')['backup']);
        self::assertContains('platform.backup_confirmed', $this->db->query('SELECT action FROM POS_platform_audit')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertFalse($d['signup_enabled'], 'Zet niets aan');

        // Sprint 20: na 91 dagen moet het terugzetten opnieuw geoefend worden.
        $this->clock->advance(91 * 86400);
        $p = $this->platformLogin();
        self::assertFalse(array_column($p->json('GET', '/api/v1/platform/launch')['data']['checks'], 'ok', 'key')['backup']);
    }

    public function testTestMailReportsTheRealResultAndTheReason(): void
    {
        $this->platformUser();
        $p = $this->platformLogin();
        $d = $p->json('POST', '/api/v1/platform/launch/test-mail')['data'];
        self::assertSame(['sent' => true, 'to' => 'wiet@example.test', 'error' => null], $d['test_mail']);

        // De mailserver weigert: niet "verstuurd", maar de reden; het punt blijft rood.
        $this->db->query('DELETE FROM POS_mail_outbox');
        $this->mailer->fail = true;
        $d = $p->json('POST', '/api/v1/platform/launch/test-mail')['data'];
        self::assertSame([false, 'Testfout'], [$d['test_mail']['sent'], $d['test_mail']['error']]);
        self::assertFalse(array_column($d['checks'], 'ok', 'key')['mail']);
        self::assertArrayHasKey('driver', $d['mail']);
        self::assertStringNotContainsString('password', strtolower((string) json_encode($d['mail'])), 'Geen geheimen');

        // MAIL_DRIVER=log: zeggen dat er niets verstuurd wordt.
        $this->mailer->fail = false;
        $this->appConfig = ['mail.driver' => 'log'];
        $p = $this->platformLogin();
        $d = $p->json('POST', '/api/v1/platform/launch/test-mail')['data'];
        self::assertFalse($d['test_mail']['sent']);
        self::assertStringContainsString('MAIL_DRIVER=log', (string) $d['test_mail']['error']);
        self::assertFalse(array_column($d['checks'], 'ok', 'key')['mail']);
    }
}
