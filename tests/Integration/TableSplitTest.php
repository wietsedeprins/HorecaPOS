<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use App\Services\Tasks\TaskRunner;
use Tests\Support\TestClient;

/**
 * Sprint 14 (S8–S10): een tafel splitsen in delen (5A, 5B …), regels verplaatsen, een naam per
 * rekening, en per deel afrekenen.
 */
final class TableSplitTest extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;
    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->o = $this->bootstrapOrganization('Café Splits');
        $this->owner = $this->login('eigenaar@example.test');
        $org = $this->o['org'];
        $this->owner->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt']);
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        foreach (['Pils' => 250, 'Cola' => 220, 'Wijn' => 400] as $name => $price) {
            $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas['Bar'], 'name' => $name, 'variants' => [['price_cents' => $price]]]);
        }
        foreach ($this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR) as $n => $id) {
            $this->ids[strtolower((string) $n)] = (int) $id;
        }
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 5, 'to' => 6]);
        $tables = $this->db->query('SELECT name, id FROM POS_tables WHERE location_id = ?', [$this->o['location']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['t5'] = (int) $tables['5'];
        $this->ids['t6'] = (int) $tables['6'];
        $this->db->query('UPDATE POS_tables SET seats = 2 WHERE id = ?', [$this->ids['t6']]);
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Mia', null, '593712');
    }

    private function device(): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.141');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['manager'], 'pin' => '593712']);
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);

        return $d;
    }

    /** @param array<string, int> $items @param array<string, mixed> $meta @return array<string, mixed> */
    private function order(TestClient $d, array $items, array $meta = [], ?string $uuid = null): array
    {
        $lines = [];
        foreach ($items as $name => $qty) {
            $lines[] = ['variant_id' => $this->ids[$name], 'quantity' => $qty];
        }
        $r = $d->json('POST', '/api/v1/pos/orders/' . ($uuid ?? Uuid::v7()) . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => $meta + ['order_type' => 'table', 'table_id' => $this->ids['t5']], 'lines' => $lines]);

        return $r['data'] ?? [];
    }

    /** @return array<string, int> productnaam => regel-id */
    private function lineIds(array $order): array
    {
        $out = [];
        foreach ($order['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                $out[strtolower($l['product_name'])] = $l['id'];
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function partsOf(TestClient $d, int $tableId): array
    {
        foreach ($d->json('GET', '/api/v1/pos/floor')['data']['tables'] as $t) {
            if ($t['id'] === $tableId) {
                return $t['orders'];
            }
        }

        return [];
    }

    public function testSplitMoveLabelAndPayPerPart(): void
    {
        $d = $this->device();
        $a = $this->order($d, ['pils' => 2, 'cola' => 1, 'wijn' => 1], ['label' => 'Jan']);
        self::assertSame('A', $a['table']['part']);
        self::assertSame('5', $a['table']['display'], 'Niet gesplitst: gewoon "5"');
        self::assertSame('Jan', $a['label']);
        $lines = $this->lineIds($a);

        // Splitsen: cola en wijn naar een nieuwe rekening 5B "Els".
        $b = $d->json('POST', '/api/v1/pos/orders/' . $a['uuid'] . '/split', ['new_uuid' => $bUuid = Uuid::v7(), 'line_ids' => [$lines['cola'], $lines['wijn']], 'label' => 'Els'])['data'];
        self::assertSame(200, $d->status(), $d->last->content());
        self::assertSame(['B', '5B', 'Els', 620], [$b['table']['part'], $b['table']['display'], $b['label'], $b['total_cents']]);
        $a = $d->json('GET', '/api/v1/pos/orders/' . $a['uuid'])['data'];
        self::assertSame(['5A', 500], [$a['table']['display'], $a['total_cents']]);
        $parts = $this->partsOf($d, $this->ids['t5']);
        self::assertSame([['A', 'Jan'], ['B', 'Els']], array_map(static fn (array $o): array => [$o['part'], $o['label']], $parts));
        self::assertContains('order.split', $this->auditActions($this->o['org']));

        // Dezelfde vraag nog eens (bv. na een verbroken verbinding): zelfde antwoord, niets dubbel.
        $again = $d->json('POST', '/api/v1/pos/orders/' . $a['uuid'] . '/split', ['new_uuid' => $bUuid, 'line_ids' => []])['data'];
        self::assertSame([$b['uuid'], 620], [$again['uuid'], $again['total_cents']]);

        // Keukenbon van de wijn: bij de nieuwe rekening; de bar ziet "5B · Els".
        $kds = $this->db->query("SELECT COUNT(*) FROM POS_order_sends s JOIN POS_orders o ON o.id = s.order_id WHERE o.uuid = ?", [Uuid::toBinary($b['uuid'])])->fetchColumn();
        self::assertSame(1, (int) $kds, 'Eén kopie van de bon (zelfde tijd en status), geen nieuwe afdruk');

        // Regel terug van 5B naar 5A.
        $d->json('POST', '/api/v1/pos/orders/' . $b['uuid'] . '/move-lines', ['target_uuid' => $a['uuid'], 'line_ids' => [$lines['cola']]]);
        self::assertSame(200, $d->status(), $d->last->content());
        self::assertSame(400, $d->json('GET', '/api/v1/pos/orders/' . $b['uuid'])['data']['total_cents']);
        self::assertSame(720, $d->json('GET', '/api/v1/pos/orders/' . $a['uuid'])['data']['total_cents']);

        // Naam en gasten wijzigen; de naam komt niet in het logboek.
        $l = $d->json('POST', '/api/v1/pos/orders/' . $b['uuid'] . '/label', ['label' => 'Familie Peeters', 'covers' => 2])['data'];
        self::assertSame(['Familie Peeters', 2], [$l['label'], $l['covers']]);
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM POS_order_events WHERE payload LIKE '%Peeters%'")->fetchColumn());

        // Een deel bestaat al: 409; deel E bestaat niet; een tafel van 2 stoelen heeft maar 2 delen.
        $this->order($d, ['pils' => 1], ['table_part' => 'B']);
        self::assertSame(409, $d->status());
        $this->order($d, ['pils' => 1], ['table_part' => 'E']);
        self::assertSame(422, $d->status());
        $this->order($d, ['pils' => 1], ['table_id' => $this->ids['t6'], 'table_part' => 'C']);
        self::assertSame(422, $d->status());

        // 5B (wijn) afrekenen: de tafel heet weer gewoon "5".
        $wine = $this->lineIds($d->json('GET', '/api/v1/pos/orders/' . $b['uuid'])['data'])['wijn'];
        $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => [['order_line_id' => $wine, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'tendered_cents' => 400]]]);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame('closed', $d->json('GET', '/api/v1/pos/orders/' . $b['uuid'])['data']['status']);
        self::assertSame('5', $d->json('GET', '/api/v1/pos/orders/' . $a['uuid'])['data']['table']['display']);
        self::assertCount(1, $this->partsOf($d, $this->ids['t5']));

        // Een (deels) afgerekende regel verhuist niet.
        $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => [['order_line_id' => $lines['pils'], 'quantity' => 1]], 'payments' => [['method' => 'cash', 'tendered_cents' => 250]]]);
        $d->json('POST', '/api/v1/pos/orders/' . $a['uuid'] . '/split', ['new_uuid' => Uuid::v7(), 'line_ids' => [$lines['pils']]]);
        self::assertSame(409, $d->status());

        // Na 30 dagen: de naam van een afgesloten rekening is weg.
        $this->db->query("UPDATE POS_orders SET closed_at = '2026-10-01 12:00:00' WHERE uuid = ?", [Uuid::toBinary($b['uuid'])]);
        $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(TaskRunner::class)->runDue();
        self::assertNull($this->db->query('SELECT label FROM POS_orders WHERE uuid = ?', [Uuid::toBinary($b['uuid'])])->fetchColumn() ?: null);
        self::assertSame('Jan', $this->db->query('SELECT label FROM POS_orders WHERE uuid = ?', [Uuid::toBinary($a['uuid'])])->fetchColumn(), 'Open rekening: naam blijft');
    }

    public function testMoveAndMergeWithParts(): void
    {
        $d = $this->device();
        $a = $this->order($d, ['pils' => 1]);
        $b = $d->json('POST', '/api/v1/pos/orders/' . $a['uuid'] . '/split', ['new_uuid' => Uuid::v7(), 'line_ids' => []])['data'];
        self::assertSame(['B', 0], [$b['table']['part'], $b['total_cents']], 'Lege nieuwe rekening');

        // 5B naar de vrije tafel 6: daar is het gewoon deel A.
        $moved = $d->json('POST', '/api/v1/pos/orders/' . $b['uuid'] . '/move', ['table_id' => $this->ids['t6']])['data'];
        self::assertSame(['A', '6'], [$moved['table']['part'], $moved['table']['display']]);
        // Naar een bezette tafel: conflict (samenvoegen kan wel).
        $d->json('POST', '/api/v1/pos/orders/' . $b['uuid'] . '/move', ['table_id' => $this->ids['t5']]);
        self::assertSame(409, $d->status());
        $merged = $d->json('POST', '/api/v1/pos/orders/' . $a['uuid'] . '/merge', ['source_uuid' => $b['uuid']])['data'];
        self::assertSame(200, $d->status(), $d->last->content());
        self::assertSame('5', $merged['table']['display']);

        // Een tafel kan maximaal 4 delen hebben (tafel 5 heeft 4 stoelen).
        foreach (['B', 'C', 'D'] as $part) {
            $r = $d->json('POST', '/api/v1/pos/orders/' . $a['uuid'] . '/split', ['new_uuid' => Uuid::v7(), 'line_ids' => []])['data'];
            self::assertSame($part, $r['table']['part']);
        }
        $d->json('POST', '/api/v1/pos/orders/' . $a['uuid'] . '/split', ['new_uuid' => Uuid::v7(), 'line_ids' => []]);
        self::assertSame(409, $d->status());
        self::assertSame('no_free_part', $d->json('POST', '/api/v1/pos/orders/' . $a['uuid'] . '/split', ['new_uuid' => Uuid::v7()])['error']['code'] ?? null);
    }

    public function testTableNameUpTo40Characters(): void
    {
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $name = 'Grote tafel aan het raam (terras links)';
        $r = $this->owner->json('POST', '/api/v1/floor/tables', ['location_id' => $this->o['location'], 'floor_area_id' => $zaal, 'name' => $name, 'seats' => 8]);
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());
        self::assertSame($name, $this->db->query('SELECT name FROM POS_tables WHERE id = ?', [$r['data']['id']])->fetchColumn());
        $this->owner->json('POST', '/api/v1/floor/tables', ['location_id' => $this->o['location'], 'floor_area_id' => $zaal, 'name' => str_repeat('x', 41)]);
        self::assertSame(422, $this->owner->status());
    }
}
