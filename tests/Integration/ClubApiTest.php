<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 9: drankkaart (B1), evenementen (B2), ledenprijzen (B3), vrijwilligers (B4) en kasboek (B5).
 */
final class ClubApiTest extends ApiTestCase
{
    /** @var array<string, int> */
    private array $ids = [];
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    /**
     * Vereniging (niet btw-plichtig), vakje = € 1,00, ledenprijzen aan.
     * Pils € 2,00 = 2 vakjes (lid € 1,50), Cola € 2,00 = 2 vakjes, Croque € 6,00 (geen vakjes),
     * Drankkaart € 20,00 (voorverkoop), Spaghetti € 12,00 (alleen tijdens evenementen).
     */
    private function setUpClub(bool $settings = true): void
    {
        $this->o = $this->bootstrapOrganization('VC De Hoek');
        $this->owner = $this->login('eigenaar@example.test');
        $o = $this->owner;
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt']);
        if ($settings) {
            $o->json('PUT', $this->q('/api/v1/club/settings'), ['token_value_cents' => 100, 'member_prices_enabled' => true]);
            self::assertSame(200, $o->status(), (string) json_encode($o->last->content()));
        }
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$this->o['org']])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $drinks = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $food = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Eten'])['data']['id'];
        $cards = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Kaarten'])['data']['id'];
        foreach ([
            ['Pils', $drinks, 'Bar', ['price_cents' => 200, 'token_count' => 2, 'member_price_cents' => 150], []],
            ['Cola', $drinks, 'Bar', ['price_cents' => 200, 'token_count' => 2], []],
            ['Croque', $food, 'Keuken', ['price_cents' => 600], []],
            ['Drankkaart 20', $cards, null, ['price_cents' => 2000, 'token_count' => 5], ['is_token_card' => true]],
            ['Spaghetti', $food, 'Keuken', ['price_cents' => 1200], ['only_in_events' => true]],
        ] as [$name, $cat, $area, $variant, $extra]) {
            $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $area !== null ? (int) $areas[$area] : null, 'name' => $name, 'variants' => [$variant]] + $extra);
            self::assertSame(201, $o->status(), $name . ' ' . $o->last->content());
        }
        foreach ($this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$this->o['org']])->fetchAll() as $r) {
            $this->ids[strtolower($r['name'])] = (int) $r['id'];
        }
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $o->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 5]);
        foreach ($this->db->query('SELECT name, id FROM POS_tables WHERE location_id = ?', [$this->o['location']])->fetchAll(\PDO::FETCH_KEY_PAIR) as $n => $id) {
            $this->ids['t' . $n] = (int) $id;
        }
        $this->ids['waiter'] = $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Tom', null, '4826');
        $this->ids['manager'] = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Penningmeester', 'pm@example.test', '593712', true);
    }

    private function q(string $path, string $extra = ''): string
    {
        return $path . (str_contains($path, '?') ? '&' : '?') . 'location_id=' . $this->o['location'] . $extra;
    }

    private function device(): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.82');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);

        return $d;
    }

    private function as(TestClient $d, string $who, ?string $pin = null): void
    {
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids[$who], 'pin' => $pin ?? ['waiter' => '4826', 'manager' => '593712'][$who]]);
        self::assertSame(200, $d->status(), "Aanmelden als $who");
    }

    /** @param array<string, int> $items @return array<string, mixed> bestelling */
    private function order(TestClient $d, string $table, array $items, array $meta = [], ?string $uuid = null): array
    {
        $lines = [];
        foreach ($items as $v => $q) {
            $lines[] = ['variant_id' => $this->ids[$v], 'quantity' => $q];
        }

        return $d->json('POST', '/api/v1/pos/orders/' . ($uuid ?? Uuid::v7()) . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids[$table]] + $meta, 'lines' => $lines])['data'] ?? [];
    }

    /** @return list<array{order_line_id: int, quantity: int}> */
    private function all(array $order): array
    {
        $out = [];
        foreach ($order['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                if ($l['voided_at'] === null) {
                    $out[] = ['order_line_id' => $l['id'], 'quantity' => $l['quantity']];
                }
            }
        }

        return $out;
    }

    private function pay(TestClient $d, array $order, array $payments): array
    {
        return $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $this->all($order), 'payments' => $payments]);
    }

    private function openDrawer(TestClient $d): void
    {
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        self::assertSame(201, $d->status());
    }

    private function closeAndZ(TestClient $d): array
    {
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => $d->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'], 'counts' => []]);
        $z = $d->json('POST', '/api/v1/pos/reports/z')['data'];
        self::assertSame(201, $d->status());

        return $z;
    }

    // ---------------------------------------------------------------- B1 drankkaart

    public function testTokensPayOnlyTokenLinesAndPrepaidCardsAreNotRevenue(): void
    {
        $this->setUpClub();
        $d = $this->device();
        $this->openDrawer($d);
        $this->as($d, 'waiter');

        // Een drankkaart verkopen (€ 20 cash): voorverkoop, geen omzet. Niet met vakjes te betalen.
        $card = $this->order($d, 't1', ['drankkaart 20' => 1]);
        self::assertTrue($card['sends'][0]['lines'][0]['is_prepaid']);
        self::assertNull($card['sends'][0]['lines'][0]['token_count']);
        $r = $this->pay($d, $card, [['method' => 'tokens']]);
        self::assertSame(422, $d->status());
        self::assertStringContainsString('Niets op dit ticket', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->pay($d, $card, [['method' => 'cash', 'tendered_cents' => 2000]]);
        self::assertSame(201, $d->status());

        // 2 pils (4 vakjes) + croque: vakjes voor de pils, cash voor de rest.
        $o = $this->order($d, 't2', ['pils' => 2, 'croque' => 1]);
        self::assertSame(['Pils' => 2, 'Croque' => null], array_column(array_merge(...array_column($o['sends'], 'lines')), 'token_count', 'product_name'));
        $this->pay($d, $o, [['method' => 'tokens', 'amount_cents' => 300], ['method' => 'cash']]);
        self::assertSame(422, $d->status(), 'Bedrag moet precies de regels met vakjes zijn');
        self::assertStringContainsString('4 vakjes', $d->last->content());
        $this->pay($d, $o, [['method' => 'tokens', 'tip_cents' => 50], ['method' => 'cash']]);
        self::assertSame(422, $d->status(), 'Geen fooi op een drankkaart');
        $t = $this->pay($d, $o, [['method' => 'tokens'], ['method' => 'cash', 'tendered_cents' => 1000]])['data'];
        self::assertSame(201, $d->status(), (string) json_encode($t));
        self::assertSame([['tokens', 400, 4], ['cash', 600, null]], array_map(static fn (array $p): array => [$p['method'], $p['amount_cents'], $p['tokens'] ?? null], $t['payments']));
        self::assertSame(1000, $t['total_cents']);

        // Vakjes teruggeven voor 1 pils; voor een cashticket kan dat niet.
        $pilsLine = array_values(array_filter($t['lines'], static fn (array $l): bool => $l['product_name'] === 'Pils'))[0];
        $refund = $d->json('POST', '/api/v1/pos/tickets/' . $t['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'tokens', 'reason' => 'Lauw',
            'lines' => [['ticket_line_id' => $pilsLine['id'], 'quantity' => 1]], 'approver_user_id' => $this->ids['manager'], 'approver_pin' => '593712'])['data'] ?? null;
        self::assertSame(201, $d->status(), $d->last->content());
        self::assertSame([['tokens', 200, 2]], array_map(static fn (array $p): array => [$p['method'], $p['amount_cents'], $p['tokens'] ?? null], $refund['payments']));
        $cardTicket = (int) $this->db->query("SELECT t.id FROM POS_tickets t JOIN POS_ticket_lines l ON l.ticket_id = t.id WHERE l.product_name = 'Drankkaart 20'")->fetchColumn();
        $d->json('POST', '/api/v1/pos/tickets/' . $cardTicket . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'tokens', 'reason' => 'Test', 'approver_user_id' => $this->ids['manager'], 'approver_pin' => '593712']);
        self::assertSame(422, $d->status());

        // Z-rapport: omzet 1000 - 200 = 800 (zonder de drankkaart), voorverkoop 2000, 4 - 2 = 2 vakjes.
        $z = $this->closeAndZ($d);
        self::assertSame(800, $z['net_total_cents']);
        self::assertSame(2000, $z['prepaid_cents']);
        $pay = array_column($z['payments'], null, 'method');
        self::assertSame([200, 2], [$pay['tokens']['amount_cents'], $pay['tokens']['tokens']]);
        self::assertSame(2600, $pay['cash']['amount_cents'], 'Cash: drankkaart 20 + croque 6');

        // Rapporten en dagboek: geen dubbele omzet.
        $o = $this->login('eigenaar@example.test');
        $day = $z['business_date'];
        $ov = $o->json('GET', $this->q("/api/v1/analytics/overview?from=$day&to=$day"))['data'];
        self::assertSame([800, 2000], [$ov['current']['net_cents'] ?? $ov['net_cents'] ?? null, $ov['current']['prepaid_cents'] ?? $ov['prepaid_cents'] ?? null]);
        $book = $o->json('GET', $this->q("/api/v1/accounting/daybook?from=$day&to=$day"))['data'];
        self::assertTrue($book['club']);
        self::assertSame([2000, 200, 800, ['Dranken' => 200, 'Eten' => 600]], [$book['days'][0]['prepaid_cents'], $book['days'][0]['tokens_cents'], $book['days'][0]['net_cents'], $book['days'][0]['categories']]);
        self::assertSame(['cash'], $book['methods'], 'Vakjes zijn geen ontvangst');
        $o->json('GET', $this->q("/api/v1/accounting/daybook?from=$day&to=$day&format=csv"));
        self::assertStringContainsString('Voorverkoop drankkaarten;Betaald met drankkaart;Netto omzet', $o->last->content());
        self::assertSame('intact', $o->json('POST', '/api/v1/journal/verify', ['location_id' => $this->o['location']])['data']['status']);

        // Drankkaart uitgezet in de vestiging: geen vakjes meer.
        $o->json('PUT', $this->q('/api/v1/club/settings'), ['token_value_cents' => null, 'member_prices_enabled' => true]);
        $this->clock->advance(86400);
        $d->forgetCsrf();
        $this->openDrawer($d);
        $o2 = $this->order($d, 't3', ['pils' => 1]);
        $this->pay($d, $o2, [['method' => 'tokens']]);
        self::assertSame(422, $d->status());
        self::assertStringContainsString('niet gebruikt', $d->last->content());
    }

    // ---------------------------------------------------------------- B2 evenementen

    public function testEventPricesOnlyInEventsCostsAndReport(): void
    {
        $this->setUpClub();
        $d = $this->device();
        $this->openDrawer($d);
        $this->order($d, 't1', ['spaghetti' => 1]);
        self::assertSame(422, $d->status(), 'Spaghetti alleen tijdens een evenement');
        self::assertStringContainsString('Alleen te koop tijdens een evenement', $d->last->content());

        $o = $this->owner;
        $id = $o->json('POST', $this->q('/api/v1/events'), ['name' => 'Eetfestijn', 'starts_on' => '2026-11-11', 'ends_on' => '2026-11-12'])['data']['id'];
        self::assertSame(201, $o->status());
        $o->json('POST', $this->q('/api/v1/events'), ['name' => 'Fout', 'starts_on' => '2026-11-12', 'ends_on' => '2026-11-11']);
        self::assertSame(422, $o->status());
        $o->json('PUT', $this->q("/api/v1/events/$id/prices"), ['prices' => [['variant_id' => $this->ids['spaghetti'], 'price_cents' => null], ['variant_id' => $this->ids['pils'], 'price_cents' => 250]]]);
        self::assertSame(200, $o->status());
        $version = (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$this->o['org']])->fetchColumn();
        $o->json('POST', $this->q("/api/v1/events/$id/activate"), ['active' => true]);
        self::assertGreaterThan($version, (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$this->o['org']])->fetchColumn());

        // De kassa ziet het evenement, de evenementprijs en de spaghetti.
        $cat = $d->json('GET', '/api/v1/catalog')['data'];
        self::assertSame('Eetfestijn', $cat['event']['name']);
        $variants = [];
        foreach ($cat['products'] as $p) {
            foreach ($p['variants'] as $v) {
                $variants[$p['name']] = $v;
            }
        }
        self::assertSame([250, true], [$variants['Pils']['price_cents'], $variants['Pils']['is_event_price']]);
        self::assertArrayHasKey('Spaghetti', $variants);
        self::assertSame(100, $cat['token_value_cents']);

        $ord = $this->order($d, 't1', ['spaghetti' => 1, 'pils' => 2]);
        self::assertSame(201, $d->status(), $d->last->content());
        $byName = [];
        foreach ($ord['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                $byName[$l['product_name']] = [$l['unit_price_cents'], $l['price_source']];
            }
        }
        self::assertSame(['Spaghetti' => [1200, 'normal'], 'Pils' => [250, 'event']], $byName);
        $t = $this->pay($d, $ord, [['method' => 'cash', 'tendered_cents' => 2000]])['data'];
        self::assertSame(1700, $t['total_cents']);

        // Uitgave uit de lade tijdens het evenement (categorie Aankopen) en een factuur.
        $cats = array_column($d->json('GET', '/api/v1/pos/cash/categories')['data']['categories'], 'id', 'name');
        self::assertSame(['Aankopen', 'Storting naar de bank', 'Wisselgeld van de bank', 'Onkostenvergoeding', 'Andere'], array_keys($cats));
        $d->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_in', 'amount_cents' => 1000, 'reason' => 'Fout', 'category_id' => $cats['Aankopen']]);
        self::assertSame(422, $d->status(), 'Aankopen is een uitgave');
        $d->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_out', 'amount_cents' => 1500, 'reason' => 'IJs', 'category_id' => $cats['Aankopen']]);
        self::assertSame(200, $d->status(), $d->last->content());
        $o->json('POST', $this->q("/api/v1/events/$id/costs"), ['amount_cents' => 4000, 'description' => 'Factuur traiteur']);
        self::assertSame(201, $o->status());

        $r = $o->json('GET', $this->q("/api/v1/events/$id/report"))['data'];
        self::assertSame([1, 1700, 0, 5500, -3800], [$r['tickets'], $r['revenue_cents'], $r['prepaid_cents'], $r['costs_cents'], $r['result_cents']]);
        self::assertSame(['IJs (Aankopen)', 'Factuur traiteur'], array_column($r['costs'], 'description'));
        $o->json('GET', $this->q("/api/v1/events/$id/report", '&format=csv'));
        self::assertStringStartsWith("\xEF\xBB\xBFEvenement;Eetfestijn", $o->last->content());
        self::assertStringContainsString('Resultaat (omzet - kosten);-38,00', $o->last->content());
        self::assertSame($id, (int) $this->db->query('SELECT event_id FROM POS_tickets WHERE id = ?', [$t['id']])->fetchColumn());

        // Stoppen: spaghetti weer niet te koop; een evenement met tickets kan niet weg.
        $o->json('POST', $this->q("/api/v1/events/$id/activate"), ['active' => false]);
        $this->order($d, 't2', ['spaghetti' => 1]);
        self::assertSame(422, $d->status());
        $o->json('DELETE', $this->q("/api/v1/events/$id"));
        self::assertSame(409, $o->status());

        // Rechten: de penningmeester (manager) mag, een kelner in beheer niet.
        $pm = $this->login('pm@example.test');
        $pm->json('POST', $this->q('/api/v1/events'), ['name' => 'Kwis', 'starts_on' => '2026-12-01']);
        self::assertSame(201, $pm->status());
        $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Kelner', 'k@example.test', null, true);
        $k = $this->login('k@example.test');
        $k->json('POST', $this->q('/api/v1/events'), ['name' => 'Fuif', 'starts_on' => '2026-12-01']);
        self::assertContains($k->status(), [401, 403]);
        self::assertContains('event.activated', $this->auditActions($this->o['org']));
    }

    // ---------------------------------------------------------------- B3 ledenprijzen

    public function testMemberPricesPerOrderAndEventPriceWins(): void
    {
        $this->setUpClub(false);
        $d = $this->device();
        $this->openDrawer($d);
        $o = $this->order($d, 't1', ['pils' => 1], ['is_member' => true]);
        self::assertSame([200, 'normal'], [$o['sends'][0]['lines'][0]['unit_price_cents'], $o['sends'][0]['lines'][0]['price_source']], 'Ledenprijzen staan nog uit');
        $d->json('POST', '/api/v1/pos/orders/' . $o['uuid'] . '/member', ['is_member' => true]);
        self::assertSame(409, $d->status());

        $this->owner->json('PUT', $this->q('/api/v1/club/settings'), ['token_value_cents' => 100, 'member_prices_enabled' => true]);
        $uuid = Uuid::v7();
        $o = $this->order($d, 't2', ['pils' => 1, 'cola' => 1], ['is_member' => true], $uuid);
        self::assertTrue($o['is_member']);
        $prices = array_column(array_merge(...array_column($o['sends'], 'lines')), 'unit_price_cents', 'product_name');
        self::assertSame(['Pils' => 150, 'Cola' => 200], $prices, 'Cola heeft geen ledenprijs');
        $v = $d->json('POST', "/api/v1/pos/orders/$uuid/member", ['is_member' => false])['data'];
        self::assertFalse($v['is_member']);
        $o = $this->order($d, 't2', ['pils' => 1], [], $uuid);
        $lines = array_merge(...array_column($o['sends'], 'lines'));
        self::assertSame([['Pils', 150, 'member'], ['Cola', 200, 'normal'], ['Pils', 200, 'normal']],
            array_map(static fn (array $l): array => [$l['product_name'], $l['unit_price_cents'], $l['price_source']], $lines), 'Verstuurde regels houden hun prijs; nieuwe regels weer gewoon');
        self::assertContains('order.member', $this->db->query("SELECT type FROM POS_order_events")->fetchAll(\PDO::FETCH_COLUMN));

        // Evenementprijs gaat voor de ledenprijs.
        $id = $this->owner->json('POST', $this->q('/api/v1/events'), ['name' => 'Drink', 'starts_on' => '2026-11-11'])['data']['id'];
        $this->owner->json('PUT', $this->q("/api/v1/events/$id/prices"), ['prices' => [['variant_id' => $this->ids['pils'], 'price_cents' => 100]]]);
        $this->owner->json('POST', $this->q("/api/v1/events/$id/activate"), ['active' => true]);
        $o = $this->order($d, 't3', ['pils' => 1], ['is_member' => true]);
        self::assertSame([100, 'event'], [$o['sends'][0]['lines'][0]['unit_price_cents'], $o['sends'][0]['lines'][0]['price_source']]);
    }

    // ---------------------------------------------------------------- B4 vrijwilligers

    public function testVolunteersAreAddedOnTheTillAndExpire(): void
    {
        $this->setUpClub();
        $d = $this->device();
        $this->as($d, 'waiter');
        $d->json('POST', '/api/v1/pos/volunteers', ['display_name' => 'Jens', 'pin' => '2580']);
        self::assertSame(403, $d->status(), 'Kelner mag geen personeel toevoegen');
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/volunteers', ['display_name' => 'Jens', 'pin' => '1111']);
        self::assertSame(422, $d->status(), 'Te eenvoudige PIN');
        $v = $d->json('POST', '/api/v1/pos/volunteers', ['display_name' => 'Jens', 'pin' => '2580'])['data'];
        self::assertSame(201, $d->status());
        self::assertSame('2026-11-12 04:00:00.000', $v['valid_until'], 'Tot het wisseluur na vandaag (05:00 Brussel = 04:00 UTC)');
        $this->ids['jens'] = $v['id'];
        self::assertContains('Jens', array_column($d->json('GET', '/api/v1/device')['data']['tiles'], 'display_name'));
        $this->as($d, 'jens', '2580');
        $ord = $this->order($d, 't1', ['cola' => 1]);
        self::assertSame(201, $d->status(), 'Jens mag bestellen');
        self::assertContains('user.volunteer_created', $this->auditActions($this->o['org']));

        // Aanwezigheden.
        $o = $this->owner;
        $p = $o->json('GET', $this->q('/api/v1/activity/presence?from=2026-11-11&to=2026-11-11'))['data']['days'];
        $jens = array_values(array_filter($p, static fn (array $r): bool => $r['name'] === 'Jens'))[0];
        self::assertSame(['2026-11-11', 1, 2], [$jens['business_date'], $jens['logins'], $jens['actions']], 'Aanmelding, bestelling geopend en verstuurd');

        // Na het wisseluur: weg van de tegels, aanmelden geweigerd, lopende sessie stopt.
        $this->clock->advance(17 * 3600);
        $d->json('GET', '/api/v1/pos/floor');
        self::assertContains($d->status(), [401, 419], 'Sessie van Jens is voorbij');
        self::assertNotContains('Jens', array_column($d->json('GET', '/api/v1/device')['data']['tiles'], 'display_name'));
        $d->forgetCsrf(); // toestelsessie na 17 uur vernieuwd
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $v['id'], 'pin' => '2580']);
        self::assertSame(401, $d->status());
        $o = $this->login('eigenaar@example.test');
        $users = array_column($o->json('GET', '/api/v1/users')['data']['users'], null, 'display_name');
        self::assertSame('expired', $users['Jens']['status']);

        // In beheer verlengen: weer actief tot en met morgen; leeg = onbeperkt.
        $until = $o->json('PUT', '/api/v1/users/' . $v['id'] . '/valid-until', ['valid_until' => '2026-11-13'])['data']['valid_until'];
        self::assertSame('2026-11-14 04:00:00.000', $until);
        $o->json('PUT', '/api/v1/users/' . $v['id'] . '/valid-until', ['valid_until' => '2026-01-01']);
        self::assertSame(422, $o->status());
        $users = array_column($o->json('GET', '/api/v1/users')['data']['users'], null, 'display_name');
        self::assertSame('active', $users['Jens']['status']);
        $this->as($d, 'jens', '2580');
        $o->json('PUT', '/api/v1/users/' . $this->o['owner'] . '/valid-until', ['valid_until' => '2026-11-13']);
        self::assertSame(422, $o->status(), 'Niet op je eigen account');
        self::assertNotEmpty($ord);
    }

    // ---------------------------------------------------------------- B5 kasboek

    public function testCashbookPerMonthWithCategoriesAndDifferences(): void
    {
        $this->setUpClub();
        $o = $this->owner;
        self::assertSame(5, count($o->json('GET', $this->q('/api/v1/club/settings'))['data']['categories']));
        $o->json('POST', $this->q('/api/v1/club/cash-categories'), ['name' => 'Aankopen', 'direction' => 'out']);
        self::assertSame(422, $o->status(), 'Bestaat al');
        $sponsor = $o->json('POST', $this->q('/api/v1/club/cash-categories'), ['name' => 'Sponsoring', 'direction' => 'in'])['data']['id'];
        self::assertSame(201, $o->status());

        $d = $this->device();
        $this->openDrawer($d);
        $cats = array_column($d->json('GET', '/api/v1/pos/cash/categories')['data']['categories'], 'id', 'name');
        $d->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_in', 'amount_cents' => 10000, 'reason' => 'Sponsor bakker', 'category_id' => $sponsor]);
        $d->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_out', 'amount_cents' => 8000, 'reason' => 'Naar de bank', 'category_id' => $cats['Storting naar de bank']]);
        $d->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_out', 'amount_cents' => 500, 'reason' => 'Citroenen']);
        $this->pay($d, $this->order($d, 't1', ['pils' => 2]), [['method' => 'cash', 'tendered_cents' => 400]]);
        self::assertSame(201, $d->status(), $d->last->content());
        $expected = $d->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'];
        self::assertSame(5000 + 10000 - 8000 - 500 + 400, $expected);
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => $expected - 100, 'counts' => [], 'note' => 'Tekort']);

        $book = $o->json('GET', $this->q('/api/v1/club/cashbook?month=2026-11'))['data'];
        self::assertCount(1, $book['sessions']);
        $s = $book['sessions'][0];
        self::assertSame([5000, 400, 0, 10000, 8500, $expected, $expected - 100, -100], [$s['opening_float_cents'], $s['sales_cents'], $s['refunds_cents'], $s['in_cents'], $s['out_cents'], $s['expected_cents'], $s['counted_cents'], $s['difference_cents']]);
        self::assertSame([['in', 'Sponsoring', 10000], ['uit', 'Storting naar de bank', 8000], ['uit', 'Zonder categorie', 500]],
            array_map(static fn (array $c): array => [$c['direction'], $c['category'], $c['amount_cents']], $book['by_category']));
        $o->json('GET', $this->q('/api/v1/club/cashbook?month=2026-11&format=csv'));
        self::assertStringStartsWith("\xEF\xBB\xBFKasboek 2026-11", $o->last->content());
        self::assertStringContainsString(';-1,00', $o->last->content());
        $o->json('GET', $this->q('/api/v1/club/cashbook?month=2026-13'));
        self::assertSame(422, $o->status());
    }
}
