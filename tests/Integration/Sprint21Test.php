<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Clock\FixedClock;
use App\Core\Uuid;
use App\Modules\Orders\OfflineSyncService;
use Tests\Support\TestClient;

/**
 * Sprint 21A: kassa zonder internet — de wachtrij doorsturen (POST /api/v1/pos/offline).
 *
 * Uitgangspunt: het geld is ontvangen, dus wat kan, wordt geboekt (eventueel gemarkeerd); alleen
 * wat echt niet kan, wordt geweigerd en met het volledige pakket bewaard.
 */
final class Sprint21Test extends ApiTestCase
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
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 333]]]);
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Keuken'], 'name' => 'Steak',
            'tax_label_eat_in' => 'B', 'tax_label_take_away' => 'C', 'variants' => [['price_cents' => 2400]]]);
        $variants = $this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['pils'] = (int) $variants['Pils'];
        $this->ids['steak'] = (int) $variants['Steak'];
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 3]);
        $tables = $this->db->query('SELECT name, id FROM POS_tables WHERE location_id = ?', [$this->o['location']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['t1'] = (int) $tables['1'];
        $this->ids['t2'] = (int) $tables['2'];
        $this->ids['waiter'] = $this->createUser($org, $this->o['location'], 'waiter', 'Kelner', null, '4826');
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Manager', null, '593712');
    }

    private function device(string $ip = '192.0.2.80', string $name = 'Toog'): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => $name, 'type' => 'pos'])['data']['pairing_code'];
        $device = $this->client($ip);
        $device->json('POST', '/api/v1/device/pair', ['code' => $code]);

        return $device;
    }

    private function as(TestClient $device, string $who): void
    {
        $pins = ['waiter' => '4826', 'manager' => '593712'];
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids[$who], 'pin' => $pins[$who]]);
        self::assertSame(200, $device->status(), "Aanmelden als $who");
    }

    /** Wat de kassa offline bewaart voor één bestelling. @return array<string, mixed> */
    private function sendOp(string $orderUuid, array $order, array $lines, string $at, string $who = 'waiter'): array
    {
        return ['type' => 'send', 'id' => Uuid::v7(), 'order_uuid' => $orderUuid, 'order' => $order, 'lines' => $lines,
            'occurred_at' => $at, 'user_id' => $this->ids[$who] ?? 999999, 'offline_ref' => 'T1-0001'];
    }

    /** @param list<array<string, mixed>> $lines @param list<array<string, mixed>> $payments @return array<string, mixed> */
    private function payOp(array $lines, array $payments, int $total, string $at, string $ref = 'T1-0001', string $who = 'waiter'): array
    {
        return ['type' => 'pay', 'id' => Uuid::v7(), 'lines' => $lines, 'payments' => $payments, 'total_cents' => $total,
            'occurred_at' => $at, 'user_id' => $this->ids[$who] ?? 999999, 'offline_ref' => $ref];
    }

    /** @return array<string, mixed> */
    private function line(string $variant, int $qty, int $charged): array
    {
        return ['uuid' => Uuid::v7(), 'variant_id' => $this->ids[$variant], 'quantity' => $qty, 'charged_unit_cents' => $charged];
    }

    /** @param list<array<string, mixed>> $ops @return array<string, mixed> */
    private function sync(TestClient $device, array $ops): array
    {
        $body = $device->json('POST', '/api/v1/pos/offline', ['ops' => $ops]);
        self::assertSame(200, $device->status(), (string) $device->last?->content());

        return $body['data'];
    }

    private function journalIntact(): void
    {
        $r = $this->owner->json('POST', '/api/v1/journal/verify', ['location_id' => $this->o['location']])['data'];
        self::assertSame('intact', $r['status'], json_encode($r, JSON_THROW_ON_ERROR));
    }

    // ---------------------------------------------------------------- tests

    public function testOfflineSaleIsBookedWithRealTimeAndReplayIsHarmless(): void
    {
        $this->setUpShop();
        $pos = $this->device();
        $this->as($pos, 'manager');
        $pos->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        self::assertSame(201, $pos->status());
        $this->as($pos, 'waiter');

        // 12:00 sync; de verkoop gebeurde om 11:55 (vers genoeg voor de keuken).
        $order = Uuid::v7();
        $pils = $this->line('pils', 2, 333);
        $steak = $this->line('steak', 1, 2400);
        $ops = [
            $this->sendOp($order, ['order_type' => 'table', 'table_id' => $this->ids['t1']], [$pils, $steak], '2026-11-11T11:55:00Z'),
            $this->payOp([['line_uuid' => $pils['uuid'], 'quantity' => 2], ['line_uuid' => $steak['uuid'], 'quantity' => 1]],
                [['method' => 'cash', 'amount_cents' => 3065, 'tendered_cents' => 3100]], 3065, '2026-11-11T11:58:00Z'),
        ];
        $r = $this->sync($pos, $ops);
        self::assertSame(0, $r['pending']);
        self::assertSame(['done', 'done'], array_column($r['results'], 'status'), json_encode($r, JSON_THROW_ON_ERROR));
        self::assertSame(1, $r['results'][1]['ticket_number']);

        $t = $this->db->query('SELECT total_cents, offline_ref, sold_at, offline_flags, business_date, cash_session_id FROM POS_tickets')->fetch();
        // Cash wordt afgerond op 5 cent, zoals online.
        self::assertSame([3066, 'T1-0001', '2026-11-11 11:58:00.000', null, '2026-11-11'], [(int) $t['total_cents'], $t['offline_ref'], $t['sold_at'], $t['offline_flags'], $t['business_date']]);
        self::assertNotNull($t['cash_session_id']);
        self::assertSame(3065, (int) $this->db->query("SELECT SUM(amount_cents) FROM POS_cash_movements WHERE type = 'sale'")->fetchColumn());
        // De regels houden de UUID van de kassa; keukenbon gemaakt (vers).
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines WHERE uuid = ?', [Uuid::toBinary($steak['uuid'])])->fetchColumn());
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM POS_order_sends WHERE status = 'served'")->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_offline_issues')->fetchColumn());

        // Tweede poging (antwoord kwam niet aan): niets dubbel.
        $r2 = $this->sync($pos, $ops);
        self::assertSame([true, true], array_column($r2['results'], 'replayed'));
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_tickets')->fetchColumn());
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines')->fetchColumn());
        $this->journalIntact();
    }

    public function testStaleKitchenPriceChangeAndNoDrawerAreFlaggedNotRefused(): void
    {
        $this->setUpShop();
        $pos = $this->device();
        $this->as($pos, 'waiter');
        // Geen lade open; prijs van pils was offline nog € 3,00 (intussen € 3,33).
        $order = Uuid::v7();
        $pils = $this->line('pils', 2, 300);
        $steak = $this->line('steak', 1, 2400);
        $r = $this->sync($pos, [
            $this->sendOp($order, ['order_type' => 'counter'], [$pils, $steak], '2026-11-11T11:20:00Z'),
            $this->payOp([['line_uuid' => $pils['uuid'], 'quantity' => 2], ['line_uuid' => $steak['uuid'], 'quantity' => 1]],
                [['method' => 'cash', 'amount_cents' => 3000]], 3000, '2026-11-11T11:25:00Z', 'T1-0002'),
        ]);
        self::assertSame(['flagged', 'flagged'], array_column($r['results'], 'status'), json_encode($r, JSON_THROW_ON_ERROR));

        // 40 minuten oud: geen keukenbon meer, als geserveerd geboekt.
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM POS_order_sends WHERE status <> 'served'")->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_print_jobs')->fetchColumn());

        $t = $this->db->query('SELECT total_cents, cash_session_id, offline_flags FROM POS_tickets')->fetch();
        self::assertSame(3000, (int) $t['total_cents'], 'De klant betaalde de offline prijs.');
        self::assertNull($t['cash_session_id']);
        self::assertSame('no_drawer', $t['offline_flags']);
        $issues = $this->db->query('SELECT op_type, status, flags, amount_cents, offline_ref FROM POS_offline_issues ORDER BY id')->fetchAll();
        self::assertSame(['send', 'flagged', 'price_changed'], [$issues[0]['op_type'], $issues[0]['status'], $issues[0]['flags']]);
        self::assertSame(['pay', 'flagged', 'no_drawer', 3000, 'T1-0002'], [$issues[1]['op_type'], $issues[1]['status'], $issues[1]['flags'], (int) $issues[1]['amount_cents'], $issues[1]['offline_ref']]);
        $this->journalIntact();
    }

    public function testOccupiedTableGoesToAnotherPartAndNextRoundFollows(): void
    {
        $this->setUpShop();
        $online = $this->device('192.0.2.81', 'Tablet');
        $this->as($online, 'manager');
        $online->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(),
            'order' => ['order_type' => 'table', 'table_id' => $this->ids['t1']], 'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 1]]]);
        self::assertSame(201, $online->status());

        $pos = $this->device();
        $this->as($pos, 'waiter');
        $order = Uuid::v7();
        $meta = ['order_type' => 'table', 'table_id' => $this->ids['t1']];
        $r = $this->sync($pos, [
            $this->sendOp($order, $meta, [$this->line('pils', 1, 333)], '2026-11-11T11:50:00Z'),
            $this->sendOp($order, $meta, [$this->line('pils', 2, 333)], '2026-11-11T11:52:00Z'),
        ]);
        self::assertSame(['flagged', 'done'], array_column($r['results'], 'status'), json_encode($r, JSON_THROW_ON_ERROR));
        $alias = OfflineSyncService::alias($order);
        self::assertSame([$alias, $alias], array_column($r['results'], 'order_uuid'));
        $parts = $this->db->query("SELECT table_part, (SELECT SUM(quantity) FROM POS_order_lines l WHERE l.order_id = o.id) q FROM POS_orders o WHERE status = 'open' ORDER BY table_part")->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(['A' => '1', 'B' => '3'], $parts, 'Nooit samengevoegd: de offline rekening wordt deel B.');
        self::assertSame('table_conflict', $this->db->query('SELECT flags FROM POS_offline_issues')->fetchColumn());
    }

    public function testClosedDayBooksOnNextDayAndDoublePaymentIsKeptAndFlagged(): void
    {
        $this->setUpShop();
        $online = $this->device('192.0.2.81', 'Tablet');
        $this->as($online, 'manager');
        $online->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 0]);

        // De kassa ging offline om 11:00; ze bestelde en rekende af. Online sloot de manager de dag.
        $pos = $this->device();
        $this->as($pos, 'waiter');
        $orderUuid = Uuid::v7();
        $pils = $this->line('pils', 1, 333);
        $sendOp = $this->sendOp($orderUuid, ['order_type' => 'counter'], [$pils], '2026-11-11T11:00:00Z');
        $payOp = $this->payOp([['line_uuid' => $pils['uuid'], 'quantity' => 1]], [['method' => 'card', 'amount_cents' => 333]], 333, '2026-11-11T11:01:00Z');
        $online->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => 0]);
        $online->json('POST', '/api/v1/pos/reports/z');
        self::assertSame(201, $online->status(), (string) $online->last?->content());

        $r = $this->sync($pos, [$sendOp, $payOp]);
        self::assertSame(['flagged', 'flagged'], array_column($r['results'], 'status'), json_encode($r, JSON_THROW_ON_ERROR));
        $t = $this->db->query('SELECT business_date, sold_at, offline_flags FROM POS_tickets')->fetch();
        self::assertSame(['2026-11-12', '2026-11-11 11:01:00.000', 'late'], [$t['business_date'], $t['sold_at'], $t['offline_flags']]);
        $details = json_decode((string) $this->db->query("SELECT details FROM POS_offline_issues WHERE op_type = 'pay'")->fetchColumn(), true);
        self::assertSame(['kind' => 'late', 'details' => ['sold_business_date' => '2026-11-11', 'booked_business_date' => '2026-11-12']], $details[0]);

        // Een tweede offline kassa rekende dezelfde regel ook af (de klant betaalde twee keer).
        $pos2 = $this->device('192.0.2.82', 'Kassa 2');
        $this->as($pos2, 'waiter');
        $r = $this->sync($pos2, [$this->payOp([['line_uuid' => $pils['uuid'], 'quantity' => 1]], [['method' => 'cash', 'amount_cents' => 335]], 335, '2026-11-11T11:02:00Z', 'T2-0001')]);
        self::assertSame('flagged', $r['results'][0]['status'], json_encode($r, JSON_THROW_ON_ERROR));
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM POS_tickets')->fetchColumn());
        self::assertSame('late,double_paid,no_drawer', $this->db->query("SELECT offline_flags FROM POS_tickets WHERE offline_ref = 'T2-0001'")->fetchColumn());
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM POS_orders WHERE status = 'open'")->fetchColumn(), 'De kopie is meteen afgesloten.');
        $this->journalIntact();
    }

    public function testWhatCannotBeBookedIsRejectedAndKept(): void
    {
        $this->setUpShop();
        $pos = $this->device();
        $this->as($pos, 'waiter');
        $unknownStaff = $this->sendOp(Uuid::v7(), ['order_type' => 'counter'], [$this->line('pils', 1, 333)], '2026-11-11T11:55:00Z', 'nobody');
        $unknownLine = $this->payOp([['line_uuid' => Uuid::v7(), 'quantity' => 1]], [['method' => 'cash', 'amount_cents' => 333]], 333, '2026-11-11T11:56:00Z');
        $pils = $this->line('pils', 1, 333);
        $send = $this->sendOp(Uuid::v7(), ['order_type' => 'counter'], [$pils], '2026-11-11T11:57:00Z');
        $tokens = $this->payOp([['line_uuid' => $pils['uuid'], 'quantity' => 1]], [['method' => 'tokens', 'tokens' => 1]], 333, '2026-11-11T11:58:00Z');
        $noUuid = $this->sendOp(Uuid::v7(), ['order_type' => 'counter'], [['variant_id' => $this->ids['pils'], 'quantity' => 1]], '2026-11-11T11:59:00Z');

        $r = $this->sync($pos, [$unknownStaff, $unknownLine, $send, $tokens, $noUuid]);
        self::assertSame(['rejected', 'rejected', 'done', 'rejected', 'rejected'], array_column($r['results'], 'status'), json_encode($r, JSON_THROW_ON_ERROR));
        $rows = $this->db->query("SELECT flags, payload FROM POS_offline_issues WHERE status = 'rejected' ORDER BY id")->fetchAll();
        self::assertCount(4, $rows);
        self::assertStringContainsString('"offline_ref":"T1-0001"', (string) $rows[1]['payload'], 'Het volledige pakket blijft bewaard voor manueel boeken.');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_tickets')->fetchColumn());
        self::assertContains('offline.rejected', $this->auditActions($this->o['org']));

        // Opnieuw doorsturen: weigering blijft één rij.
        $r = $this->sync($pos, [$unknownStaff]);
        self::assertSame(['rejected', true], [$r['results'][0]['status'], $r['results'][0]['replayed']]);
        self::assertSame(4, (int) $this->db->query("SELECT COUNT(*) FROM POS_offline_issues WHERE status = 'rejected'")->fetchColumn());
    }

    public function testClockAheadAndLimits(): void
    {
        $this->setUpShop();
        $pos = $this->device();
        $this->as($pos, 'waiter');
        $r = $this->sync($pos, [$this->sendOp(Uuid::v7(), ['order_type' => 'counter'], [$this->line('pils', 1, 333)], '2026-11-12T09:00:00Z')]);
        self::assertSame('flagged', $r['results'][0]['status']);
        self::assertSame('clock', $this->db->query('SELECT flags FROM POS_offline_issues')->fetchColumn());

        $pos->json('POST', '/api/v1/pos/offline', ['ops' => array_fill(0, OfflineSyncService::MAX_OPS + 1, ['type' => 'send'])]);
        self::assertSame(422, $pos->status());
    }

    /** De kassa geeft ook online de regel-UUID mee: een offline afrekening vindt die regel later terug. */
    public function testOnlineSendKeepsTheLineUuidOfTheDevice(): void
    {
        $this->setUpShop();
        $pos = $this->device();
        $this->as($pos, 'waiter');
        $line = $this->line('pils', 2, 9999); // charged_unit_cents wordt online genegeerd
        $view = $pos->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [$line]])['data'];
        self::assertSame(201, $pos->status());
        self::assertSame(666, $view['total_cents'], 'Online rekent de server de prijs.');
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_order_lines WHERE uuid = ?', [Uuid::toBinary($line['uuid'])])->fetchColumn());

        // Dezelfde regel-UUID in een andere batch: netjes geweigerd, geen databankfout.
        $body = $pos->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => [$line]]);
        self::assertSame(422, $pos->status());
        self::assertArrayHasKey('lines.0.uuid', $body['error']['fields']);

        // Afrekenen zonder internet op die (online verstuurde) regel, via de regel-UUID.
        $r = $this->sync($pos, [$this->payOp([['line_uuid' => $line['uuid'], 'quantity' => 2]], [['method' => 'card', 'amount_cents' => 666]], 666, '2026-11-11T11:59:00Z')]);
        self::assertSame('done', $r['results'][0]['status'], json_encode($r, JSON_THROW_ON_ERROR));
    }

    public function testManagerSeesAndResolvesOfflineIssuesInBeheer(): void
    {
        $this->setUpShop();
        $pos = $this->device();
        $this->as($pos, 'waiter');
        $pils = $this->line('pils', 2, 300);
        $this->sync($pos, [
            $this->sendOp(Uuid::v7(), ['order_type' => 'counter'], [$pils], '2026-11-11T11:58:00Z'),
            $this->sendOp(Uuid::v7(), ['order_type' => 'counter'], [$this->line('steak', 1, 2400)], '2026-11-11T11:59:00Z', 'nobody'),
        ]);
        $loc = $this->o['location'];

        $d = $this->owner->json('GET', '/api/v1/offline-issues?location_id=' . $loc)['data'];
        self::assertSame(200, $this->owner->status());
        self::assertSame([2, true], [$d['open'], $d['can_resolve']]);
        $byStatus = array_column($d['issues'], null, 'status');
        self::assertSame(['price_changed'], $byStatus['flagged']['flags']);
        self::assertSame('Pils', $byStatus['flagged']['details'][0]['details']['product']);
        self::assertSame(['rejected'], $byStatus['rejected']['flags']);
        self::assertSame(['1 × Steak à € 24,00'], $byStatus['rejected']['summary'], 'Leesbaar voor manueel boeken.');
        self::assertNull($byStatus['flagged']['summary']);

        $this->owner->json('POST', '/api/v1/offline-issues/' . $byStatus['flagged']['id'] . '/resolve', ['note' => 'prijs ok']);
        self::assertSame(200, $this->owner->status());
        $this->owner->json('POST', '/api/v1/offline-issues/' . $byStatus['flagged']['id'] . '/resolve', []);
        self::assertSame(409, $this->owner->status());
        self::assertSame(1, $this->owner->json('GET', '/api/v1/offline-issues?location_id=' . $loc)['data']['open']);
        $all = $this->owner->json('GET', '/api/v1/offline-issues?location_id=' . $loc . '&status=all')['data']['issues'];
        self::assertCount(2, $all);
        $resolved = array_values(array_filter($all, static fn (array $i): bool => $i['resolved_at'] !== null))[0];
        self::assertSame(['prijs ok', 'Eigenaar Café De Hoek'], [$resolved['note'], $resolved['resolved_by']]);
        self::assertContains('offline.resolved', $this->auditActions($this->o['org']));

        // Andere vereniging ziet en wijzigt niets.
        $other = $this->bootstrapOrganization('Café Elders', 'elders@example.test');
        $client = $this->login('elders@example.test');
        $client->json('GET', '/api/v1/offline-issues?location_id=' . $loc);
        self::assertSame(403, $client->status());
        $client->json('POST', '/api/v1/offline-issues/' . $byStatus['rejected']['id'] . '/resolve', []);
        self::assertSame(404, $client->status());
        self::assertNotNull($other);
    }

    public function testSyncNeedsAStaffSessionOnAPosDevice(): void
    {
        $this->setUpShop();
        $pos = $this->device();
        $pos->json('POST', '/api/v1/pos/offline', ['ops' => []]);
        self::assertSame(401, $pos->status());

        $this->owner->json('POST', '/api/v1/pos/offline', ['ops' => []]);
        self::assertContains($this->owner->status(), [401, 403]);
    }
}
