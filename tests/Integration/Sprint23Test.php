<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 23: waarborgen (bekers, flessen, bakken) en leeggoed bij de drankenhandel.
 */
final class Sprint23Test extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;
    /** @var array<string, int> */
    private array $ids = [];

    private function setUpClub(): void
    {
        $this->o = $this->bootstrapOrganization('VC De Hoek');
        $this->owner = $this->login('eigenaar@example.test');
        $o = $this->owner;
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt']);
        $o->json('PUT', $this->q('/api/v1/club/settings'), ['token_value_cents' => 50, 'member_prices_enabled' => false]);
        $o->json('PUT', '/api/v1/members/settings', ['members_required' => false, 'season_end' => '08-31', 'digital_tokens' => true]);
        $drinks = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $dep = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Waarborgen'])['data']['id'];
        $bar = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Bar'", [$this->o['org']])->fetchColumn();

        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $dep, 'production_area_id' => $bar, 'name' => 'Beker', 'is_deposit' => true,
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 100, 'token_count' => 1]]]);
        self::assertSame(201, $o->status(), $o->last->content());
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $dep, 'name' => 'Bak 24', 'is_deposit' => true, 'variants' => [['price_cents' => 390]]]);
        foreach ($this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$this->o['org']])->fetchAll() as $r) {
            $this->ids[strtolower($r['name'])] = (int) $r['id'];
        }
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $drinks, 'production_area_id' => $bar, 'name' => 'Pils',
            'variants' => [['price_cents' => 250, 'token_count' => 5, 'deposit_variant_id' => $this->ids['beker']]]]);
        self::assertSame(201, $o->status(), $o->last->content());
        $this->ids['pils'] = (int) $this->db->query("SELECT v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE p.name = 'Pils' AND v.organization_id = ?", [$this->o['org']])->fetchColumn();
        $this->ids['waiter'] = $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Tom', null, '4826');
        $this->ids['manager'] = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Penningmeester', 'pm@example.test', '593712', true);
    }

    private function q(string $path): string
    {
        return $path . (str_contains($path, '?') ? '&' : '?') . 'location_id=' . $this->o['location'];
    }

    private function device(): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.123');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['manager'], 'pin' => '593712']);
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 1000]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['waiter'], 'pin' => '4826']);
        self::assertSame(200, $d->status());

        return $d;
    }

    /** @param array<string, int> $items @return array<string, mixed> */
    private function sell(TestClient $d, array $items, array $payments = [['method' => 'cash']]): array
    {
        $lines = [];
        foreach ($items as $v => $q) {
            $lines[] = ['variant_id' => $this->ids[$v], 'quantity' => $q];
        }
        $order = $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'], 'lines' => $lines])['data'];
        self::assertSame(201, $d->status(), $d->last->content());
        $sel = [];
        foreach ($order['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                $sel[] = ['order_line_id' => $l['id'], 'quantity' => $l['quantity']];
            }
        }
        $t = $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $sel, 'payments' => $payments]);
        self::assertSame(201, $d->status(), $d->last->content());

        return $t['data'];
    }

    public function testDepositArticleCatalogRulesAndDeviceCatalog(): void
    {
        $this->setUpClub();
        $beker = $this->db->query("SELECT * FROM POS_products WHERE organization_id = ? AND name = 'Beker'", [$this->o['org']])->fetch();
        self::assertSame(1, (int) $beker['is_deposit']);
        self::assertNull($beker['production_area_id'], 'Geen bon naar de bar');
        self::assertSame(['D', 'D', 0], [$beker['tax_label_eat_in'], $beker['tax_label_take_away'], (int) $beker['on_qr_menu']]);
        self::assertNull($this->db->query('SELECT token_count FROM POS_product_variants WHERE id = ?', [$this->ids['beker']])->fetchColumn(), 'Waarborg niet met vakjes');

        // Koppeling alleen naar een waarborgartikel.
        $cat = (int) $beker['category_id'];
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'name' => 'Fout', 'variants' => [['price_cents' => 100, 'deposit_variant_id' => $this->ids['pils']]]]);
        self::assertSame(422, $this->owner->status());
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'name' => 'Fout2', 'is_deposit' => true, 'is_token_card' => true, 'variants' => [['price_cents' => 100]]]);
        self::assertSame(422, $this->owner->status());
        // Beker is gekoppeld: geen gewoon product meer maken.
        $this->owner->json('PUT', '/api/v1/catalog/products/' . $beker['id'], ['category_id' => $cat, 'name' => 'Beker', 'tax_label_eat_in' => 'D', 'tax_label_take_away' => 'D',
            'is_deposit' => false, 'variants' => [['id' => $this->ids['beker'], 'price_cents' => 100]]]);
        self::assertSame(422, $this->owner->status(), 'Koppeling eerst losmaken');

        $d = $this->device();
        $catalog = $d->json('GET', '/api/v1/catalog')['data'];
        $byName = array_column($catalog['products'], null, 'name');
        self::assertTrue($byName['Beker']['is_deposit']);
        self::assertSame(['variant_id' => $this->ids['beker'], 'quantity' => 1], $byName['Pils']['variants'][0]['deposit']);
        // Beker verborgen → koppeling valt weg op de kassa.
        $this->owner->json('POST', '/api/v1/catalog/products/' . $beker['id'] . '/archive');
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        $catalog = $d->json('GET', '/api/v1/catalog')['data'];
        $byName = array_column($catalog['products'], null, 'name');
        self::assertArrayNotHasKey('Beker', $byName);
        self::assertNull($byName['Pils']['variants'][0]['deposit']);
    }

    public function testSaleReturnCashAndMemberWriteOffAndReports(): void
    {
        $this->setUpClub();
        $d = $this->device();
        // 4 pils + 4 bekers, cash.
        $t = $this->sell($d, ['pils' => 4, 'beker' => 4]);
        self::assertSame(1400, $t['total_cents']);
        // Waarborg niet met de drankkaart te betalen: alleen de pils (4 × 5 vakjes).
        $this->sell($d, ['pils' => 1, 'beker' => 1], [['method' => 'tokens'], ['method' => 'cash']]);

        // 2 bekers cash terug.
        $uuid = Uuid::v7();
        $r = $d->json('POST', '/api/v1/pos/deposits/returns', ['return_uuid' => $uuid, 'lines' => [['variant_id' => $this->ids['beker'], 'quantity' => 2]]]);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame([200, 200, null], [$r['data']['amount_cents'], $r['data']['cash_cents'], $r['data']['tokens']]);
        // Tweede poging: dezelfde teruggave, niet dubbel.
        $d->json('POST', '/api/v1/pos/deposits/returns', ['return_uuid' => $uuid, 'lines' => [['variant_id' => $this->ids['beker'], 'quantity' => 2]]]);
        self::assertSame(200, $d->status());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_deposit_returns')->fetchColumn());
        // Geen waarborg: weigeren.
        $d->json('POST', '/api/v1/pos/deposits/returns', ['return_uuid' => Uuid::v7(), 'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 1]]]);
        self::assertSame(422, $d->status());

        // Op het saldo van een lid: 1 beker = € 1 = 2 vakjes van € 0,50.
        $jan = $this->owner->json('POST', '/api/v1/members', ['first_name' => 'Jan', 'last_name' => 'Peeters'])['data']['member'];
        $r = $d->json('POST', '/api/v1/pos/deposits/returns', ['return_uuid' => Uuid::v7(), 'member_id' => $jan['id'], 'lines' => [['variant_id' => $this->ids['beker'], 'quantity' => 1]]]);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame([100, 0, 2, 2], [$r['data']['amount_cents'], $r['data']['cash_cents'], $r['data']['tokens'], $r['data']['member_balance']]);
        self::assertSame('deposit', $this->db->query('SELECT kind FROM POS_member_token_movements WHERE member_id = ?', [$jan['id']])->fetchColumn());

        // Lade: 1000 + 1400 + 100 (beker bij de drankkaartbetaling) − 200 terug.
        $cash = $d->json('GET', '/api/v1/pos/cash')['data'];
        self::assertSame(2300, $cash['session']['expected_cents'], json_encode($cash));

        // X-rapport: omzet zonder waarborgen.
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['manager'], 'pin' => '593712']);
        $x = $d->json('GET', '/api/v1/pos/reports/x')['data'];
        self::assertSame(1250, $x['net_total_cents'], '5 pils; de 5 bekers zijn geen omzet');
        self::assertSame(['received_cents' => 500, 'returned_cents' => 300, 'returned_count' => 2, 'returned_cash_cents' => 200, 'returned_token_cents' => 100, 'returned_tokens' => 2, 'net_cents' => 200], $x['deposits']);
        self::assertSame(-200, $x['cash_movements']['deposit_return']);

        // Beheer: saldo en afboeken.
        $ov = $this->owner->json('GET', $this->q('/api/v1/deposits'))['data'];
        $beker = array_values(array_filter($ov['items'], fn (array $i): bool => $i['variant_id'] === $this->ids['beker']))[0];
        self::assertSame([5, 3, 2, 200], [$beker['issued_qty'], $beker['returned_qty'], $beker['outstanding_qty'], $beker['outstanding_cents']]);
        $this->owner->json('POST', $this->q('/api/v1/deposits/write-off'), ['reason' => 'Fuif voorbij', 'lines' => [['variant_id' => $this->ids['beker'], 'quantity' => 3]]]);
        self::assertSame(422, $this->owner->status(), 'Niet meer dan er uitstaan');
        $this->owner->json('POST', $this->q('/api/v1/deposits/write-off'), ['reason' => 'Fuif voorbij', 'lines' => [['variant_id' => $this->ids['beker'], 'quantity' => 2]]]);
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());
        $ov = $this->owner->json('GET', $this->q('/api/v1/deposits'))['data'];
        self::assertSame(['issued_cents' => 500, 'returned_cents' => 300, 'written_off_cents' => 200, 'outstanding_cents' => 0], $ov['totals']);
        self::assertContains('deposit.write_off', $this->auditActions($this->o['org']));

        // De penningmeester (manager) mag afboeken en bekijken.
        $pm = $this->login('pm@example.test');
        $pm->json('GET', $this->q('/api/v1/deposits'));
        self::assertSame(200, $pm->status());

        // Z-rapport en dagtabel: omzet zonder waarborgen.
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => 2300]);
        self::assertSame(200, $d->status(), $d->last->content());
        $z = $d->json('POST', '/api/v1/pos/reports/z', ['confirm_offline' => true]);
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame(1250, $z['data']['net_total_cents']);
        $days = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Analytics\DailySales::class);
        $t = $days->totals($this->o['org'], $this->o['location'], '2026-11-01', '2026-11-30');
        self::assertSame([500, 1750], [$t['deposit_cents'], $t['sales_cents']], 'Dagtabel: waarborgen apart');
    }

    public function testOfflineDepositReturnIsSyncedOnce(): void
    {
        $this->setUpClub();
        $d = $this->device();
        $this->sell($d, ['pils' => 2, 'beker' => 2]);
        $id = Uuid::v7();
        $op = ['type' => 'deposit', 'id' => $id, 'user_id' => $this->ids['waiter'], 'occurred_at' => '2026-11-11T11:30:00Z', 'offline_ref' => 'T1-0003',
            'lines' => [['variant_id' => $this->ids['beker'], 'quantity' => 2]], 'total_cents' => 200];
        $r = $d->json('POST', '/api/v1/pos/offline', ['ops' => [$op]]);
        self::assertSame(200, $d->status(), $d->last->content());
        self::assertSame('done', $r['data']['results'][0]['status'], json_encode($r));
        $r = $d->json('POST', '/api/v1/pos/offline', ['ops' => [$op]]);
        self::assertTrue($r['data']['results'][0]['replayed']);
        $row = $this->db->query('SELECT offline_ref, cash_cents, occurred_at FROM POS_deposit_returns')->fetch();
        self::assertSame(['T1-0003', 200, '2026-11-11 11:30:00.000'], [$row['offline_ref'], (int) $row['cash_cents'], $row['occurred_at']]);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_deposit_returns')->fetchColumn());
        // Andere prijs dan op het toestel: geboekt, gemarkeerd.
        $op3 = ['id' => Uuid::v7(), 'total_cents' => 150] + $op;
        $r = $d->json('POST', '/api/v1/pos/offline', ['ops' => [$op3]]);
        self::assertSame('flagged', $r['data']['results'][0]['status']);
        self::assertSame('deposit', $this->db->query("SELECT op_type FROM POS_offline_issues WHERE flags LIKE '%amount_mismatch%'")->fetchColumn());
    }

    public function testQrOrderAddsDepositAutomatically(): void
    {
        $this->appConfig = ['app.url' => 'https://app.example.test'];
        $this->setUpClub();
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 1]);
        $this->owner->json('PUT', $this->q('/api/v1/qr/settings'), ['enabled' => true, 'requires_confirmation' => true, 'only_when_open' => false]);
        $cards = $this->owner->json('POST', $this->q('/api/v1/qr/cards'))['data']['cards'];
        $code = substr($cards[0]['url'], strlen('https://app.example.test/t/'));
        $guest = $this->client('203.0.113.60');
        $menu = $guest->json('GET', "/api/v1/guest/$code/menu", [], false)['data'];
        self::assertSame(200, $guest->status(), $guest->last->content());
        $names = array_column($menu['products'], 'name');
        self::assertContains('Pils', $names);
        self::assertNotContains('Beker', $names, 'Waarborg zelf niet op het menu');
        $pils = array_values(array_filter($menu['products'], static fn (array $p): bool => $p['name'] === 'Pils'))[0];
        self::assertSame([100, 'Beker'], [$pils['variants'][0]['deposit_cents'], $pils['variants'][0]['deposit_name']]);
        $guest->json('POST', "/api/v1/guest/$code/orders", ['lines' => [['variant_id' => $this->ids['pils'], 'quantity' => 3]]], false);
        self::assertSame(201, $guest->status(), $guest->last->content());
        $lines = $this->db->query('SELECT variant_id, quantity, unit_price_cents FROM POS_guest_order_lines ORDER BY id')->fetchAll();
        self::assertSame([[$this->ids['pils'], 3, 250], [$this->ids['beker'], 3, 100]], array_map(static fn (array $l): array => [(int) $l['variant_id'], (int) $l['quantity'], (int) $l['unit_price_cents']], $lines));

        // Aanvaarden aan de kassa: de beker wordt een waarborgregel.
        $d = $this->device();
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['manager'], 'pin' => '593712']);
        $id = (int) $this->db->query('SELECT id FROM POS_guest_orders')->fetchColumn();
        $d->json('POST', "/api/v1/pos/guest-orders/$id/accept");
        self::assertSame(200, $d->status(), $d->last->content());
        self::assertSame(1, (int) $this->db->query('SELECT is_deposit FROM POS_order_lines WHERE variant_id = ?', [$this->ids['beker']])->fetchColumn());
    }

    public function testSupplierEmpties(): void
    {
        $this->setUpClub();
        $o = $this->owner;
        $s = $o->json('POST', '/api/v1/suppliers', ['name' => 'Drankenhandel Peeters'])['data'];
        self::assertSame(201, $o->status(), $o->last->content());
        $o->json('POST', '/api/v1/suppliers', ['name' => 'Drankenhandel Peeters']);
        self::assertSame(422, $o->status(), 'Dubbele naam');
        $sid = $s['id'];
        $o->json('POST', $this->q('/api/v1/empties'), ['supplier_id' => $sid, 'variant_id' => $this->ids['bak 24'], 'direction' => 'out', 'quantity' => 1, 'unit_cents' => 390]);
        self::assertSame(422, $o->status(), 'Niets terug te brengen');
        $o->json('POST', $this->q('/api/v1/empties'), ['supplier_id' => $sid, 'variant_id' => $this->ids['pils'], 'direction' => 'in', 'quantity' => 1, 'unit_cents' => 390]);
        self::assertSame(422, $o->status(), 'Geen waarborgartikel');
        $o->json('POST', $this->q('/api/v1/empties'), ['supplier_id' => $sid, 'variant_id' => $this->ids['bak 24'], 'direction' => 'in', 'quantity' => 10, 'unit_cents' => 390, 'reference' => 'LB-123']);
        self::assertSame(201, $o->status(), $o->last->content());
        $r = $o->json('POST', $this->q('/api/v1/empties'), ['supplier_id' => $sid, 'variant_id' => $this->ids['bak 24'], 'direction' => 'out', 'quantity' => 4, 'unit_cents' => 390])['data'];
        self::assertSame([6, 2340, 390], [$r['balances'][0]['qty'], $r['balances'][0]['cents'], $r['balances'][0]['last_unit_cents']]);
        self::assertSame(2340, $r['total_cents']);
        // Leverancier uit: geen nieuwe bewegingen.
        $o->json('PUT', '/api/v1/suppliers/' . $sid, ['name' => 'Drankenhandel Peeters', 'is_active' => false]);
        $o->json('POST', $this->q('/api/v1/empties'), ['supplier_id' => $sid, 'variant_id' => $this->ids['bak 24'], 'direction' => 'out', 'quantity' => 1, 'unit_cents' => 390]);
        self::assertSame(422, $o->status());
        self::assertContains('supplier.empties', $this->auditActions($this->o['org']));
    }
}
