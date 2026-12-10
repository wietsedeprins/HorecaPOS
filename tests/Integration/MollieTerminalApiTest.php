<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 10 (N13): betaalterminal via Mollie (point of sale), met een nagebootste Mollie-API.
 */
final class MollieTerminalApiTest extends ApiTestCase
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
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'name' => 'Pils', 'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 350]]]);
        $this->ids['pils'] = (int) $this->db->query('SELECT v.id FROM POS_product_variants v WHERE v.organization_id = ?', [$org])->fetchColumn();
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 3]);
        $this->ids['t1'] = (int) $this->db->query("SELECT id FROM POS_tables WHERE location_id = ? AND name = '1'", [$this->o['location']])->fetchColumn();
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Manager', null, '593712');
    }

    private function device(): TestClient
    {
        $data = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Tablet', 'type' => 'tablet'])['data'];
        $device = $this->client('192.0.2.44');
        $device->json('POST', '/api/v1/device/pair', ['code' => $data['pairing_code']]);
        $this->ids['device'] = (int) $data['device_id'];
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids['manager'], 'pin' => '593712']);
        $device->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);

        return $device;
    }

    private function configureMollie(): int
    {
        $o = $this->owner;
        $o->json('PUT', '/api/v1/terminals/provider', ['type' => 'mollie', 'api_key' => 'sup_sk_verkeerd']);
        self::assertSame(422, $o->status(), 'Geen Mollie-sleutel');
        $o->json('PUT', '/api/v1/terminals/provider', ['type' => 'mollie', 'api_key' => ' ' . $this->mollie->apiKey . ' ']);
        self::assertSame(200, $o->status(), $o->last->content());
        $t = $o->json('POST', '/api/v1/terminals', ['location_id' => $this->o['location'], 'pairing_code' => 'term_TestToog123', 'name' => 'Toog'])['data'];
        self::assertSame(201, $o->status(), $o->last->content());
        $o->json('PUT', '/api/v1/terminals/assign', ['device_id' => $this->ids['device'], 'terminal_id' => $t['id']]);
        self::assertSame(200, $o->status());

        return (int) $t['id'];
    }

    /** @return array<string, mixed> */
    private function order(TestClient $tablet, int $pils = 2): array
    {
        return $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', [
            'batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids['t1']], 'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => $pils]],
        ])['data'];
    }

    /** @return list<array{order_line_id: int, quantity: int}> */
    private function all(array $order): array
    {
        $out = [];
        foreach ($order['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                $out[] = ['order_line_id' => $l['id'], 'quantity' => $l['quantity']];
            }
        }

        return $out;
    }

    public function testMollieKeyIsEncryptedTerminalsAreListedAndPaired(): void
    {
        $this->setUpShop();
        $this->device();
        $this->configureMollie();
        $o = $this->owner;
        $settings = $o->json('GET', '/api/v1/terminals?location_id=' . $this->o['location'])['data'];
        self::assertSame(['mollie', true], [$settings['provider']['type'], $settings['provider']['api_key_set']]);
        self::assertStringNotContainsString($this->mollie->apiKey, $o->last->content());
        self::assertStringNotContainsString($this->mollie->apiKey, (string) $this->db->query('SELECT api_key_encrypted FROM POS_payment_providers')->fetchColumn());
        self::assertSame(['term_TestToog123', 'Toog', 'paired'], [$settings['terminals'][0]['external_id'] ?? 'term_TestToog123', $settings['terminals'][0]['name'], $settings['terminals'][0]['status']]);

        // Verbinding testen = terminals ophalen; een id in een verkeerde vorm of een onbekende terminal: duidelijke fout.
        self::assertSame(2, $o->json('POST', '/api/v1/terminals/test')['data']['readers']);
        $o->json('POST', '/api/v1/terminals', ['location_id' => $this->o['location'], 'pairing_code' => 'AB12CD34', 'name' => 'Fout']);
        self::assertSame(422, $o->status());
        $o->json('POST', '/api/v1/terminals', ['location_id' => $this->o['location'], 'pairing_code' => 'term_Onbekend1', 'name' => 'Fout']);
        self::assertSame(404, $o->status(), $o->last->content());
        self::assertSame(['online' => true, 'state' => 'active', 'battery' => null], array_intersect_key(
            $o->json('GET', '/api/v1/terminals/' . $settings['terminals'][0]['id'] . '/status')['data'], ['online' => 1, 'state' => 1, 'battery' => 1]));

        // Verkeerde sleutel bij Mollie: begrijpelijke fout.
        $o->json('PUT', '/api/v1/terminals/provider', ['type' => 'mollie', 'api_key' => 'test_ditisnietdejuistesleutel123']);
        $o->json('POST', '/api/v1/terminals/test');
        self::assertContains($o->status(), [401, 403, 502], $o->last->content());
        self::assertStringContainsString('Mollie weigert de API-sleutel', $o->last->content());
    }

    public function testPaymentOnMollieTerminalIsIdempotentLinkedCancelledAndRefunded(): void
    {
        $this->appConfig = ['app.url' => 'https://pos.example.test'];
        $this->setUpShop();
        $tablet = $this->device();
        $this->configureMollie();
        $order = $this->order($tablet);

        $uuid = Uuid::v7();
        $p = $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 700, 'tip_cents' => 50, 'description' => 'Tafel 1'])['data'];
        self::assertSame(201, $tablet->status(), $tablet->last->content());
        self::assertSame('pending', $p['status']);
        $tr = $this->mollie->lastPaymentId();
        $req = array_values(array_filter($this->mollie->requests, static fn (array $r): bool => $r['method'] === 'POST' && $r['path'] === 'payments'))[0];
        self::assertSame(['currency' => 'EUR', 'value' => '7.50'], $req['body']['amount'], 'Bedrag + fooi');
        self::assertSame(['pointofsale', 'term_TestToog123', $uuid], [$req['body']['method'], $req['body']['terminalId'], $req['headers']['Idempotency-Key']]);
        self::assertMatchesRegularExpression('#^https://pos\.example\.test/api/v1/webhooks/mollie/[A-Za-z0-9_-]{43}$#', (string) $req['body']['webhookUrl']);

        // Zelfde uuid opnieuw: geen tweede betaling.
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 700, 'tip_cents' => 50]);
        self::assertCount(1, $this->mollie->payments);

        // Webhook: verkeerd geheim genegeerd; juist geheim → de server vraagt de status zelf op.
        $hook = substr((string) $req['body']['webhookUrl'], strlen('https://pos.example.test'));
        $stranger = $this->client('203.0.113.9');
        $stranger->json('POST', $hook, ['id' => $tr], false);
        self::assertSame('pending', $this->db->query('SELECT status FROM POS_terminal_payments')->fetchColumn(), 'Mollie zegt nog "open"');
        $this->mollie->pay($tr);
        $stranger->json('POST', '/api/v1/webhooks/mollie/' . str_repeat('x', 43), ['id' => $tr], false);
        self::assertSame('pending', $this->db->query('SELECT status FROM POS_terminal_payments')->fetchColumn());
        $stranger->json('POST', $hook, ['id' => $tr], false);
        self::assertSame('succeeded', $this->db->query('SELECT status FROM POS_terminal_payments')->fetchColumn());

        $ticket = $tablet->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $this->all($order),
            'payments' => [['method' => 'card', 'amount_cents' => 700, 'tip_cents' => 50, 'terminal_payment_uuid' => $uuid]]])['data'];
        self::assertSame(201, $tablet->status(), $tablet->last->content());
        self::assertStringStartsWith($tr, (string) $ticket['payments'][0]['reference']);
        self::assertStringContainsString('4242', (string) $ticket['payments'][0]['reference']);

        // Terugbetalen op de kaart via Mollie (1 pils).
        $credit = $tablet->json('POST', '/api/v1/pos/tickets/' . $ticket['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'card', 'via_terminal' => true, 'reason' => 'Klacht klant',
            'lines' => [['ticket_line_id' => $ticket['lines'][0]['id'], 'quantity' => 1]]])['data'];
        self::assertSame(201, $tablet->status(), $tablet->last->content());
        self::assertSame([['payment' => $tr, 'amount' => '3.50']], $this->mollie->refunds);
        self::assertSame(350, $credit['paid_cents']);

        // Annuleren terwijl de terminal wacht: DELETE bij Mollie.
        $u2 = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $u2, 'amount_cents' => 350]);
        $tr2 = $this->mollie->lastPaymentId();
        $c = $tablet->json('POST', "/api/v1/pos/terminal-payments/$u2/cancel")['data'];
        self::assertSame('cancelled', $c['status'], (string) json_encode($c));
        self::assertSame('canceled', $this->mollie->payments[$tr2]['status']);

        // Geweigerd op de terminal: reden.
        $u3 = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $u3, 'amount_cents' => 350]);
        $this->mollie->fail($this->mollie->lastPaymentId());
        $this->clock->advance(3);
        $f = $tablet->json('GET', "/api/v1/pos/terminal-payments/$u3")['data'];
        self::assertSame('failed', $f['status']);
        self::assertStringContainsString('geweigerd', (string) $f['reason']);

        // Mollie onbereikbaar: begrijpelijke fout, geen betaling.
        $this->mollie->down = true;
        $down = $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 350])['data'];
        self::assertSame(['failed', 'Mollie is niet bereikbaar. Controleer de internetverbinding en probeer opnieuw.'], [$down['status'], $down['reason']]);
    }
}
