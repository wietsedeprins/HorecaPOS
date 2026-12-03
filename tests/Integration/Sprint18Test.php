<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Http\Request;
use App\Core\Uuid;
use App\Modules\Analytics\Csv;
use App\Modules\Auth\StaffAuth;
use App\Modules\Payments\TicketRepository;
use App\Modules\Reports\JournalCheck;
use App\Services\Security\PasswordPolicy;
use App\Services\Tasks\TaskRunner;
use Tests\Support\TestClient;

/**
 * Sprint 18: snelheid en beveiliging na de audit (docs/audit/2026-12-*.md).
 */
final class Sprint18Test extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;
    /** @var array<string, int> */
    private array $ids = [];

    private function setUpShop(): void
    {
        $this->o = $this->bootstrapOrganization();
        $this->owner = $this->login('eigenaar@example.test');
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$this->o['org']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Bar'], 'name' => 'Pils',
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 300]]]);
        $this->ids['pils'] = (int) $this->db->query('SELECT id FROM POS_product_variants WHERE organization_id = ?', [$this->o['org']])->fetchColumn();
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 3]);
        $this->ids['t1'] = (int) $this->db->query("SELECT id FROM POS_tables WHERE location_id = ? AND name = '1'", [$this->o['location']])->fetchColumn();
        $this->ids['waiter'] = $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Kelner', null, '4826');
    }

    private function device(string $type = 'tablet', string $ip = '192.0.2.181'): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toestel ' . $type, 'type' => $type])['data']['pairing_code'];
        $d = $this->client($ip);
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);

        return $d;
    }

    private function wrongPins(TestClient $d, int $userId, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $userId, 'pin' => '9081']);
        }
    }

    public function testPinLockEscalatesMailsTheOwnerAndCanBeLifted(): void
    {
        $this->setUpShop();
        $d = $this->device();
        $w = $this->ids['waiter'];

        // 1e blokkade: 5 minuten.
        $this->wrongPins($d, $w, 5);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $w, 'pin' => '4826']);
        self::assertSame(429, $d->status(), 'Geblokkeerd, ook met de juiste PIN');
        $this->clock->advance(301);
        // 2e blokkade: 30 minuten.
        $this->wrongPins($d, $w, 5);
        $this->clock->advance(301);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $w, 'pin' => '4826']);
        self::assertSame(429, $d->status(), 'Tweede blokkade duurt langer dan 5 minuten');
        self::assertSame([], array_column($this->mailer->sent, 'subject'), 'Nog geen e-mail');
        $this->clock->advance(1500);
        // 3e blokkade: 4 uur en een e-mail aan de eigenaar.
        $this->wrongPins($d, $w, 5);
        self::assertSame(['HorecaPOS: herhaaldelijk een foute PIN'], array_column($this->mailer->sent, 'subject'));
        self::assertSame('eigenaar@example.test', $this->mailer->sent[0]['to']);
        self::assertStringContainsString('Kelner', $this->mailer->sent[0]['body']);
        self::assertStringNotContainsString('9081', $this->mailer->sent[0]['body'], 'Geen PIN in de e-mail');
        $locks = $this->db->query("SELECT JSON_EXTRACT(details, '$.lock_seconds') FROM POS_audit_log WHERE action = 'auth.pin.locked' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertSame(['300', '1800', '14400'], array_map('strval', $locks));
        $this->clock->advance(3600);
        $d->forgetCsrf();
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $w, 'pin' => '4826']);
        self::assertSame(429, $d->status(), 'Na een uur nog altijd geblokkeerd');

        // Beheer → Personeel: zichtbaar en op te heffen (met audit).
        $this->owner = $this->login('eigenaar@example.test');
        $list = $this->owner->json('GET', '/api/v1/users')['data'];
        $users = array_column($list['users'] ?? $list, null, 'id');
        self::assertTrue($users[$w]['pin_locked_recently']);
        self::assertFalse($users[$this->o['owner']]['pin_locked_recently']);
        $this->owner = $this->login('eigenaar@example.test');
        $this->owner->json('POST', "/api/v1/users/$w/pin-unlock");
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $w, 'pin' => '4826']);
        self::assertSame(200, $d->status(), 'Na het opheffen kan de medewerker weer aanmelden');
        self::assertContains('auth.pin.unlocked', $this->auditActions($this->o['org']));
        self::assertSame(0, $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(StaffAuth::class)->recentLocks($this->o['org'], $w), 'Teller begint opnieuw');
    }

    public function testOwnersAndManagersNeedASixDigitPin(): void
    {
        $this->setUpShop();
        $mgr = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Mia', null, '2846');
        $d = $this->device();
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $mgr, 'pin' => '2846']);
        self::assertSame([409, 'pin_change_required'], [$d->status(), $d->last !== null ? json_decode($d->last->content(), true)['error']['code'] : null]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $mgr, 'pin' => '2846', 'new_pin' => '5813']);
        self::assertSame(422, $d->status(), 'Nieuwe PIN te kort');
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $mgr, 'pin' => '2846', 'new_pin' => '123456']);
        self::assertSame(422, $d->status(), 'Te eenvoudig');
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $mgr, 'pin' => '1111', 'new_pin' => '581374']);
        self::assertSame(401, $d->status(), 'Oude PIN fout: niets gewijzigd');
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $mgr, 'pin' => '2846', 'new_pin' => '581374']);
        self::assertSame(200, $d->status(), $d->last->content());
        $d->json('POST', '/api/v1/device/staff/lock');
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $mgr, 'pin' => '581374']);
        self::assertSame(200, $d->status(), 'Nieuwe PIN werkt');
        self::assertContains('user.pin.changed', $this->auditActions($this->o['org']));

        // Medewerker met een andere rol: 4 cijfers blijven goed.
        $d->json('POST', '/api/v1/device/staff/lock');
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['waiter'], 'pin' => '4826']);
        self::assertSame(200, $d->status());

        // Beheer: PIN instellen voor een manager vraagt 6 cijfers, voor een kelner niet.
        $this->owner->json('PUT', "/api/v1/users/$mgr/pin", ['pin' => '4826']);
        self::assertSame(422, $this->owner->status());
        $this->owner->json('PUT', "/api/v1/users/$mgr/pin", ['pin' => '482613']);
        self::assertSame(200, $this->owner->status());
        $this->owner->json('PUT', "/api/v1/users/{$this->ids['waiter']}/pin", ['pin' => '7193']);
        self::assertSame(200, $this->owner->status());
        $this->owner->json('POST', '/api/v1/users', ['display_name' => 'Nieuwe manager', 'pin' => '7193',
            'roles' => [['location_id' => $this->o['location'], 'role_id' => $this->roleId($this->o['org'], 'manager')]]]);
        self::assertSame(422, $this->owner->status());
    }

    public function testBackofficeLockIsPerIpSoAStrangerCannotLockOutTheOwner(): void
    {
        $this->bootstrapOrganization();
        $attacker = $this->client('203.0.113.66');
        for ($i = 0; $i < 5; $i++) {
            $attacker->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => 'Fout-Wachtwoord-' . $i]);
        }
        $attacker->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => self::PASSWORD]);
        self::assertSame(429, $attacker->status(), 'Dat IP-adres is geblokkeerd voor dit account');
        self::assertContains('auth.login.locked', $this->auditActions(1));
        // De eigenaar zelf (ander IP-adres) kan gewoon aanmelden.
        $this->login('eigenaar@example.test');

        // Over veel IP-adressen samen: 50 per uur per e-mailadres.
        for ($i = 0; $i < 45; $i++) {
            $c = $this->client('203.0.113.' . (100 + intdiv($i, 4)));
            $c->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => 'Fout-Wachtwoord-' . $i]);
        }
        $c = $this->client('198.51.100.200');
        $c->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => self::PASSWORD]);
        self::assertSame(429, $c->status(), 'Na 50 fouten per uur over alle IP-adressen: dicht');
        $this->clock->advance(3601);
        $c->forgetCsrf();
        $c->json('POST', '/api/v1/auth/login', ['email' => 'eigenaar@example.test', 'password' => self::PASSWORD]);
        self::assertSame(200, $c->status(), 'Na een uur weer open');
    }

    public function testCommonPasswordsAreRefused(): void
    {
        foreach (['password1234', 'Welkom2026!!', 'azertyuiop12', '123456789012', 'aaaaaaaaaaaa', 'kort'] as $weak) {
            self::assertNotNull(PasswordPolicy::problem($weak), $weak);
        }
        foreach (['Zonnebloem-Kast-42', 'correct horse battery', self::PASSWORD] as $good) {
            self::assertNull(PasswordPolicy::problem($good), $good);
        }
        $o = $this->bootstrapOrganization();
        $owner = $this->login('eigenaar@example.test');
        $owner->json('POST', '/api/v1/users', ['display_name' => 'Zwak', 'email' => 'zwak@example.test', 'password' => 'Password1234!',
            'roles' => [['location_id' => $o['location'], 'role_id' => $this->roleId($o['org'], 'manager')]]]);
        self::assertSame(422, $owner->status());
        self::assertStringContainsString('te vaak gebruikt', $owner->last->content());
    }

    public function testTooLargeRequestGets413WithoutBeingRead(): void
    {
        $request = new Request('POST', '/api/v1/auth/login', [], [], ['Accept' => 'application/json', 'Content-Length' => (string) (Request::MAX_BODY_BYTES + 1)], [], ['REMOTE_ADDR' => '198.51.100.9', 'HTTPS' => 'on']);
        $response = $this->app(new \App\Core\Session\ArraySessionStore())->handle($request);
        self::assertSame(413, $response->status());
        self::assertSame('payload_too_large', json_decode($response->content(), true)['error']['code']);
        $ok = new Request('POST', '/api/v1/auth/login', [], [], ['Accept' => 'application/json', 'Content-Length' => '100'], [], ['REMOTE_ADDR' => '198.51.100.9', 'HTTPS' => 'on']);
        self::assertNotSame(413, $this->app(new \App\Core\Session\ArraySessionStore())->handle($ok)->status());
    }

    public function testBodyLimitFollowsPhpPostMaxSize(): void
    {
        self::assertSame(8388608, Request::iniBytes('8M'));
        self::assertSame(1073741824, Request::iniBytes('1G'));
        self::assertSame(512 * 1024, Request::iniBytes('512K'));
        self::assertSame(0, Request::iniBytes('0'));
        self::assertSame(0, Request::iniBytes(''));
        $php = Request::iniBytes((string) ini_get('post_max_size'));
        self::assertSame($php > 0 ? min(Request::MAX_BODY_BYTES, $php) : Request::MAX_BODY_BYTES, Request::maxBodyBytes());
        self::assertLessThanOrEqual(Request::MAX_BODY_BYTES, Request::maxBodyBytes());
    }

    public function testPosStatusCombinesThreeCallsWithEtag(): void
    {
        $this->setUpShop();
        $d = $this->device();
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['waiter'], 'pin' => '4826']);
        $data = $d->json('GET', '/api/v1/pos/status')['data'];
        self::assertSame(200, $d->status());
        self::assertSame(['printers', 'terminal', 'stock_low'], array_keys($data));
        $etag = array_change_key_case($d->last->headers())['etag'];
        $again = $this->app($d->session)->handle(new Request('GET', '/api/v1/pos/status', [], [], ['Accept' => 'application/json', 'If-None-Match' => $etag], $d->cookies, ['REMOTE_ADDR' => $d->ip, 'HTTPS' => 'on']));
        self::assertSame(304, $again->status());
        self::assertSame('', $again->content());
        // Iets veranderd (printer die niet reageert, met een wachtende bon): nieuwe inhoud en ETag.
        $p = $this->owner->json('POST', '/api/v1/printers', ['location_id' => $this->o['location'], 'name' => 'Bar', 'transport' => 'raw', 'address' => '192.168.1.50:9100', 'paper_width_mm' => 80]);
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());
        $this->db->query("INSERT INTO POS_print_jobs (organization_id, location_id, printer_id, type, content, status, created_at) VALUES (?, ?, ?, 'test', '', 'pending', '2026-11-11 11:00:00')",
            [$this->o['org'], $this->o['location'], $p['data']['id']]);
        $data = $d->json('GET', '/api/v1/pos/status')['data'];
        self::assertSame(['Bar'], array_column($data['printers']['problems'], 'name'));
        self::assertNotSame($etag, array_change_key_case($d->last->headers())['etag']);
    }

    public function testKitchenScreenSkipsClosedOrdersAndJournalCheckReadsTicketsInBatches(): void
    {
        $this->setUpShop();
        $d = $this->device();
        $mgr = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Mia', null, '593712');
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $mgr, 'pin' => '593712']);
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 10000]);
        $ticketIds = [];
        for ($i = 0; $i < 3; $i++) {
            $order = $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids['t1']],
                'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 2]]])['data'];
            self::assertSame(201, $d->status(), $d->last->content());
            $lines = [];
            foreach ($order['sends'] as $s) {
                foreach ($s['lines'] as $l) {
                    $lines[] = ['order_line_id' => $l['id'], 'quantity' => $l['quantity']];
                }
            }
            $t = $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $lines, 'payments' => [['method' => 'cash', 'tendered_cents' => 1000]]])['data'];
            self::assertSame(201, $d->status(), $d->last->content());
            $ticketIds[] = (int) $t['id'];
        }
        // Rondes van betaalde (gesloten) bestellingen staan nog op 'new' maar niet op het keukenscherm.
        self::assertSame(3, (int) $this->db->query("SELECT COUNT(*) FROM POS_order_sends WHERE status = 'new'")->fetchColumn());
        $kds = $this->device('kds', '192.0.2.183');
        self::assertSame([], $kds->json('GET', '/api/v1/kds')['data']['sends']);

        // Journaalinhoud in één keer = per ticket.
        $container = $this->app(new \App\Core\Session\ArraySessionStore())->container();
        $repo = $container->get(TicketRepository::class);
        $batch = $repo->journalPayloads($this->o['org'], $ticketIds);
        foreach ($ticketIds as $id) {
            self::assertSame($repo->journalPayload($this->o['org'], $id), $batch[$id]);
        }
        $pdo = $this->db->pdo();
        $before = (int) $pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1];
        $result = $container->get(JournalCheck::class)->run($this->o['org'], $this->o['location'], 1, 1000);
        $queries = (int) $pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1] - $before;
        self::assertSame('intact', $result['status']);
        self::assertLessThan(15, $queries, 'Journaalcontrole: een vast aantal query\'s, niet 4-5 per ticket');
        // Wijziging in de brontabel valt nog altijd op.
        $this->db->query("UPDATE POS_ticket_lines SET product_name = 'Gratis' WHERE ticket_id = ?", [$ticketIds[1]]);
        self::assertSame('broken', $container->get(JournalCheck::class)->run($this->o['org'], $this->o['location'], 1, 1000)['status']);
    }

    public function testDailySecurityMailAndStartLine(): void
    {
        $this->setUpShop();
        $this->db->query("INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES ('platform@example.test', 'Platform', 'x')");
        $runner = fn (): TaskRunner => $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(TaskRunner::class);
        $runner()->runDue();
        self::assertSame([], $this->mailer->sent, 'Niets gebeurd: geen melding');
        $d = $this->device();
        $this->wrongPins($d, $this->ids['waiter'], 5);
        $start = array_column($this->owner->json('GET', '/api/v1/start?location_id=' . $this->o['location'])['data']['items'], null, 'key');
        self::assertSame('warn', $start['security']['status']);
        $this->clock->advance(86401);
        $runner()->runDue();
        $subjects = array_column($this->mailer->sent, 'subject', 'to');
        self::assertSame('HorecaPOS: blokkades bij het aanmelden', $subjects['eigenaar@example.test']);
        self::assertSame('HorecaPOS platform: blokkades bij het aanmelden', $subjects['platform@example.test']);
        self::assertStringContainsString('Kelner', array_column($this->mailer->sent, 'body', 'to')['eigenaar@example.test']);
        self::assertStringNotContainsString('192.0.2', implode('', array_column($this->mailer->sent, 'body')), 'Geen IP-adressen');
        $n = count($this->mailer->sent);
        $this->clock->advance(86401);
        $runner()->runDue();
        self::assertCount($n, $this->mailer->sent, 'De volgende dag niets nieuws: geen melding');
    }

    public function testAnalyzeRunsWeeklyAtNight(): void
    {
        $this->bootstrapOrganization();
        $runner = fn (): TaskRunner => $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(TaskRunner::class);
        self::assertSame(count(TaskRunner::ANALYZE_TABLES), $runner()->runDue()['db.analyze'], 'Eerste keer meteen');
        $this->clock->advance(7 * 86400 + 60); // 12:01 UTC = 13:01 in Brussel
        self::assertArrayNotHasKey('db.analyze', $runner()->runDue(), 'Overdag niet');
        $this->clock->advance(15 * 3600); // 04:01 in Brussel
        self::assertArrayHasKey('db.analyze', $runner()->runDue(), "'s Nachts wel");
        $this->clock->advance(11 * 86400 - 6 * 3600); // meer dan 10 dagen later, overdag
        self::assertArrayHasKey('db.analyze', $runner()->runDue(), 'Te lang geleden: ook overdag');
    }

    public function testCsvNeutralizesFormulasEverywhere(): void
    {
        self::assertSame("\xEF\xBB\xBF'=HYPERLINK(\"x\");\"a;b\";-12,50\r\n", str_replace('"\'=HYPERLINK(""x"")"', "'=HYPERLINK(\"x\")", Csv::build([['=HYPERLINK("x")', 'a;b', '-12,50']])));
        $o = $this->bootstrapOrganization();
        $this->db->query('UPDATE POS_organizations SET feature_members = 1 WHERE id = ?', [$o['org']]);
        $owner = $this->login('eigenaar@example.test');
        $owner->json('POST', '/api/v1/members', ['first_name' => '=cmd|calc', 'last_name' => 'Peeters']);
        $owner->json('GET', '/api/v1/members/export');
        self::assertStringContainsString("'=cmd|calc", $owner->last->content());
        self::assertStringStartsWith("\xEF\xBB\xBF", $owner->last->content());
    }
}
