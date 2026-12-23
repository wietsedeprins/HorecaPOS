<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 21B: wisselen met PIN zonder internet (gegevens van de server), wachtrij van het toestel
 * melden (kop X-Offline-Pending) en de waarschuwing bij de dagafsluiting.
 */
final class Sprint21BTest extends ApiTestCase
{
    /** @var array<string, int> */
    private array $ids = [];
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    private function setUpShop(): void
    {
        $this->o = $this->bootstrapOrganization();
        $this->owner = $this->login('eigenaar@example.test');
        $org = $this->o['org'];
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Kaart'])['data']['id'];
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Bar'], 'name' => 'Pils',
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 300]]]);
        $this->ids['pils'] = (int) $this->db->query('SELECT id FROM POS_product_variants WHERE organization_id = ?', [$org])->fetchColumn();
        $this->ids['waiter'] = $this->createUser($org, $this->o['location'], 'waiter', 'Kelner', null, '4826');
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Manager', null, '593712');
    }

    private function device(string $ip, string $name, string $type = 'pos'): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => $name, 'type' => $type])['data']['pairing_code'];
        $device = $this->client($ip);
        $device->json('POST', '/api/v1/device/pair', ['code' => $code]);
        self::assertSame(200, $device->status(), (string) $device->last?->content());

        return $device;
    }

    /** @return array<string, mixed> */
    private function loginAs(TestClient $device, string $who, ?string $newPin = null): array
    {
        $pins = ['waiter' => '4826', 'manager' => '593712'];
        $body = ['user_id' => $this->ids[$who], 'pin' => $pins[$who]];
        if ($newPin !== null) {
            $body['new_pin'] = $newPin;
        }
        $r = $device->json('POST', '/api/v1/device/staff/login', $body);
        self::assertSame(200, $device->status(), (string) $device->last?->content());

        return $r['data']['staff'];
    }

    /** @return array<int, ?string> user_id => offline_tag */
    private function tags(TestClient $device): array
    {
        $tiles = $device->json('GET', '/api/v1/device')['data']['tiles'];
        foreach ($tiles as $t) {
            self::assertSame(['id', 'display_name', 'offline_tag'], array_keys($t), 'Geen PIN-hash of andere interne velden naar de kassa');
        }

        return array_column($tiles, 'offline_tag', 'id');
    }

    public function testOfflineLoginDataOnlyForStaffOnACashRegisterAndTagFollowsThePin(): void
    {
        $this->setUpShop();
        $pos = $this->device('192.0.2.81', 'Toog');

        $waiter = $this->loginAs($pos, 'waiter');
        self::assertSame('2026-11-12T12:00:00Z', $waiter['offline_until'], '24 uur na het aanmelden');
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', (string) $waiter['offline_tag']);
        // De PIN staat nergens in het antwoord (het CSRF-token is willekeurig hex en kan die cijfers toevallig bevatten).
        $body = json_decode((string) $pos->last?->content(), true);
        unset($body['data']['csrf_token']);
        self::assertStringNotContainsString('4826', (string) json_encode($body));

        $manager = $this->loginAs($pos, 'manager');
        self::assertNull($manager['offline_until'], 'Eigenaars en managers niet offline');
        self::assertNull($manager['offline_tag']);

        $tags = $this->tags($pos);
        self::assertSame($waiter['offline_tag'], $tags[$this->ids['waiter']]);
        self::assertNull($tags[$this->ids['manager']]);
        self::assertNull($tags[$this->o['owner']] ?? null);

        // Ander toestel: ander kenmerk (een gekopieerde opslag werkt niet op een ander toestel).
        $other = $this->device('192.0.2.82', 'Terras');
        self::assertNotSame($tags[$this->ids['waiter']], $this->tags($other)[$this->ids['waiter']]);

        // Nieuwe PIN in Beheer: kenmerk verandert, de kassa wist dan haar offline-gegevens.
        $this->owner->json('PUT', '/api/v1/users/' . $this->ids['waiter'] . '/pin', ['pin' => '7391']);
        self::assertSame(200, $this->owner->status(), (string) $this->owner->last?->content());
        self::assertNotSame($tags[$this->ids['waiter']], $this->tags($pos)[$this->ids['waiter']]);

        // Vrijwilliger met einddatum: offline niet langer dan die einddatum.
        $this->db->query('UPDATE POS_users SET valid_until = ? WHERE id = ?', ['2026-11-11 20:00:00', $this->ids['waiter']]);
        $r = $pos->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['waiter'], 'pin' => '7391']);
        self::assertSame('2026-11-11T20:00:00Z', $r['data']['staff']['offline_until']);

        // Keukenscherm: nooit.
        $kds = $this->device('192.0.2.83', 'Keuken', 'kds');
        foreach ($this->tags($kds) as $tag) {
            self::assertNull($tag);
        }
    }

    public function testOfflineLoginIsAuditedAndAManagerOfflineLoginIsFlagged(): void
    {
        $this->setUpShop();
        $pos = $this->device('192.0.2.84', 'Toog');
        $this->loginAs($pos, 'manager');
        $pos->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 0]);
        $this->loginAs($pos, 'waiter');

        $send = fn (string $who): array => ['type' => 'send', 'id' => Uuid::v7(), 'order_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'],
            'lines' => [['uuid' => Uuid::v7(), 'variant_id' => $this->ids['pils'], 'quantity' => 1, 'charged_unit_cents' => 300]],
            'occurred_at' => '2026-11-11T11:55:00Z', 'user_id' => $this->ids[$who], 'offline_ref' => null, 'offline_login' => true];
        $ops = [$send('waiter'), $send('waiter'), $send('manager')];
        $r = $pos->json('POST', '/api/v1/pos/offline', ['ops' => $ops])['data'];
        self::assertSame(['done', 'done', 'flagged'], array_column($r['results'], 'status'));

        $audit = $this->db->query("SELECT subject_id, details FROM POS_audit_log WHERE action = 'auth.pin.offline' ORDER BY subject_id")->fetchAll();
        self::assertCount(2, $audit);
        self::assertSame(['operations' => 2], json_decode((string) $audit[0]['details'], true));
        $issue = $this->db->query('SELECT flags, details FROM POS_offline_issues')->fetch();
        self::assertSame('permission', $issue['flags']);
        self::assertStringContainsString('offline_login', (string) $issue['details']);

        // Opnieuw doorsturen: geen tweede audit.
        $pos->json('POST', '/api/v1/pos/offline', ['ops' => $ops]);
        self::assertSame(2, (int) $this->db->query("SELECT COUNT(*) FROM POS_audit_log WHERE action = 'auth.pin.offline'")->fetchColumn());
    }

    public function testDeviceReportsItsQueueAndClosingTheDayWarns(): void
    {
        $this->setUpShop();
        $toog = $this->device('192.0.2.85', 'Toog');
        $terras = $this->device('192.0.2.86', 'Terras');
        $this->loginAs($toog, 'manager');

        // Terras meldt 3 wachtende verkopen (bv. net terug online, nog niemand aangemeld).
        $terras->headers['X-Offline-Pending'] = '3;' . strtotime('2026-11-11 11:40:00 UTC');
        $terras->json('GET', '/api/v1/device');
        $row = $this->db->query("SELECT offline_pending, offline_pending_since FROM POS_devices WHERE name = 'Terras'")->fetch();
        self::assertSame(3, (int) $row['offline_pending']);
        self::assertStringStartsWith('2026-11-11 11:40:00', (string) $row['offline_pending_since']);

        // Rommel in de kop: genegeerd.
        $terras->headers['X-Offline-Pending'] = 'veel';
        $terras->json('GET', '/api/v1/device');
        self::assertSame(3, (int) $this->db->query("SELECT offline_pending FROM POS_devices WHERE name = 'Terras'")->fetchColumn());

        $x = $toog->json('GET', '/api/v1/pos/reports/x')['data'];
        self::assertSame([['name' => 'Terras', 'reason' => 'pending', 'pending' => 3]], array_map(static fn (array $d): array => ['name' => $d['name'], 'reason' => $d['reason'], 'pending' => $d['pending']], $x['offline_devices']));

        $toog->json('POST', '/api/v1/pos/reports/z');
        self::assertSame(409, $toog->status());
        self::assertSame('offline_pending', $toog->last !== null ? json_decode($toog->last->content(), true)['error']['code'] : null);
        self::assertStringContainsString('Terras (3 te versturen)', (string) $toog->last?->content());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_z_reports')->fetchColumn());

        // Alles doorgestuurd: de kop zegt 0; geen waarschuwing meer.
        $terras->headers['X-Offline-Pending'] = '0';
        $terras->json('GET', '/api/v1/device');
        self::assertSame([], $toog->json('GET', '/api/v1/pos/reports/x')['data']['offline_devices']);

        // Een toestel dat de laatste uren gebruikt werd maar al 5 minuten niets liet horen.
        $this->clock->advance(300);
        $this->loginAs($toog, 'manager'); // de toog zelf blijft actief (na de automatische vergrendeling)
        $x = $toog->json('GET', '/api/v1/pos/reports/x')['data'];
        self::assertSame(['Terras'], array_column($x['offline_devices'], 'name'));
        self::assertSame('silent', $x['offline_devices'][0]['reason']);
        $toog->json('POST', '/api/v1/pos/reports/z');
        self::assertSame(409, $toog->status());

        // Bevestigd: de dag wordt toch afgesloten.
        $z = $toog->json('POST', '/api/v1/pos/reports/z', ['confirm_offline' => true]);
        self::assertSame(201, $toog->status(), (string) $toog->last?->content());
        self::assertSame('Z', $z['data']['kind']);

        // Al lang uit (meer dan 6 uur): geen waarschuwing meer.
        $this->clock->advance(7 * 3600);
        $toog->forgetCsrf(); // sessie verlopen
        $this->loginAs($toog, 'manager');
        self::assertSame([], $toog->json('GET', '/api/v1/pos/reports/x')['data']['offline_devices']);
    }
}
