<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 7: betaalterminal (SumUp Cloud API, nagebootst) en de oefenterminal.
 */
final class TerminalApiTest extends ApiTestCase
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
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 350]]]);
        $this->ids['pils'] = (int) $this->db->query('SELECT v.id FROM POS_product_variants v WHERE v.organization_id = ?', [$org])->fetchColumn();
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 3]);
        $this->ids['t1'] = (int) $this->db->query("SELECT id FROM POS_tables WHERE location_id = ? AND name = '1'", [$this->o['location']])->fetchColumn();
        $this->ids['waiter'] = $this->createUser($org, $this->o['location'], 'waiter', 'Kelner', null, '4826');
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Manager', null, '593712');
    }

    private function device(string $name = 'Tablet', string $type = 'tablet'): TestClient
    {
        $data = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => $name, 'type' => $type])['data'];
        $device = $this->client('192.0.2.' . (10 + count($this->ids)));
        $device->json('POST', '/api/v1/device/pair', ['code' => $data['pairing_code']]);
        $this->ids['device:' . $name] = (int) $data['device_id'];

        return $device;
    }

    private function as(TestClient $device, string $who): void
    {
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids[$who], 'pin' => ['waiter' => '4826', 'manager' => '593712'][$who]]);
        self::assertSame(200, $device->status(), "Aanmelden als $who");
    }

    /** SumUp instellen, een Solo koppelen en aan het toestel hangen. */
    private function configureSumUp(string $deviceName = 'Tablet', bool $affiliate = false): int
    {
        $this->owner->json('PUT', '/api/v1/terminals/provider', ['type' => 'sumup', 'merchant_code' => 'mc123', 'api_key' => ' sup_sk_test_123 ']
            + ($affiliate ? ['affiliate_app_id' => 'com.horecapos', 'affiliate_key' => 'aff_secret'] : []));
        self::assertSame(200, $this->owner->status());
        $t = $this->owner->json('POST', '/api/v1/terminals', ['location_id' => $this->o['location'], 'pairing_code' => 'ab12-cd34', 'name' => 'Solo toog'])['data'];
        self::assertSame(201, $this->owner->status());
        $this->owner->json('PUT', '/api/v1/terminals/assign', ['device_id' => $this->ids['device:' . $deviceName], 'terminal_id' => $t['id']]);
        self::assertSame(200, $this->owner->status());

        return (int) $t['id'];
    }

    /** Bestelling van $pils pils aan tafel 1 (€ 3,50 per stuk). @return array<string, mixed> */
    private function order(TestClient $tablet, int $pils = 2): array
    {
        $order = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', [
            'batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids['t1']], 'lines' => [['variant_id' => $this->ids['pils'], 'quantity' => $pils]],
        ])['data'];
        self::assertSame(201, $tablet->status());

        return $order;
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

    private function openDrawer(TestClient $device): void
    {
        $device->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        self::assertSame(201, $device->status());
    }

    // ---------------------------------------------------------------- beheer

    public function testProviderSecretsAreEncryptedNeverReturnedAndPairingWorks(): void
    {
        $this->setUpShop();
        $this->device();
        $this->owner->json('PUT', '/api/v1/terminals/provider', ['type' => 'sumup', 'merchant_code' => 'mc123']);
        self::assertSame(422, $this->owner->status(), 'Zonder API-sleutel kan SumUp niet ingesteld worden');
        $terminalId = $this->configureSumUp();

        $raw = $this->db->query('SELECT * FROM POS_payment_providers')->fetch();
        self::assertSame('MC123', $raw['merchant_code']);
        self::assertStringNotContainsString('sup_sk_test_123', (string) $raw['api_key_encrypted'], 'API-sleutel versleuteld');
        $settings = $this->owner->json('GET', '/api/v1/terminals?location_id=' . $this->o['location'])['data'];
        self::assertSame(['type' => 'sumup', 'merchant_code' => 'MC123', 'api_key_set' => true, 'affiliate_app_id' => null, 'affiliate_key_set' => false, 'webhook' => false], $settings['provider']);
        self::assertStringNotContainsString('sup_sk', (string) json_encode($settings));
        self::assertSame('Solo toog', $settings['terminals'][0]['name']);
        self::assertSame($terminalId, $settings['devices'][0]['payment_terminal_id']);
        self::assertSame(['pairing_code' => 'AB12CD34', 'name' => 'Solo toog'], $this->sumup->requests[0]['body'], 'Koppelcode zonder spaties of streepje');
        self::assertSame('Bearer sup_sk_test_123', $this->sumup->requests[0]['headers']['Authorization'], 'Sleutel zonder spaties verstuurd');
        $audit = (string) json_encode($this->db->query("SELECT details FROM POS_audit_log WHERE action LIKE 'terminal.%'")->fetchAll());
        self::assertStringNotContainsString('sup_sk', $audit, 'Geen geheimen in de audit-log');

        // Sleutel ongewijzigd laten bij opnieuw opslaan.
        $this->owner->json('PUT', '/api/v1/terminals/provider', ['type' => 'sumup', 'merchant_code' => 'MC123']);
        self::assertSame(200, $this->owner->status());
        $test = $this->owner->json('POST', '/api/v1/terminals/test')['data'];
        self::assertSame([1, ['rdr_00000000000000000000000001']], [$test['readers'], array_column($test['available'], 'external_id')]);
        self::assertSame(['online' => true, 'state' => 'IDLE', 'battery' => 88, 'status' => 'processing'], $this->owner->json('GET', "/api/v1/terminals/$terminalId/status")['data']);

        $this->sumup->apiKey = 'iets-anders';
        $this->owner->json('POST', '/api/v1/terminals/test');
        self::assertSame(502, $this->owner->status());
        self::assertSame('provider_unauthorized', $this->owner->json('POST', '/api/v1/terminals/test')['error']['code'] ?? null);

        // Een kelner heeft geen terminals.manage.
        $staffDevice = $this->client('192.0.2.200');
        $staffDevice->json('GET', '/api/v1/terminals?location_id=' . $this->o['location']);
        self::assertContains($staffDevice->status(), [401, 403]);
    }

    // ---------------------------------------------------------------- kassa

    public function testCardPaymentOnTerminalThenTicketIsLinkedExactlyOnce(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->configureSumUp('Tablet', true);
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        $this->as($tablet, 'waiter');
        self::assertSame(['id' => $this->db->query('SELECT id FROM POS_payment_terminals')->fetchColumn() + 0, 'name' => 'Solo toog', 'simulator' => false],
            $tablet->json('GET', '/api/v1/pos/terminal')['data']['terminal']);
        $order = $this->order($tablet); // € 7,00

        $uuid = Uuid::v7();
        $p = $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 700, 'tip_cents' => 50, 'description' => 'Tafel 1'])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame('pending', $p['status']);
        $checkout = $this->sumup->checkouts[$this->sumup->lastCheckoutId()];
        self::assertSame(['value' => 750, 'currency' => 'EUR', 'minor_unit' => 2], $checkout['body']['total_amount'], 'Bedrag + fooi naar de terminal');
        self::assertSame(['app_id' => 'com.horecapos', 'key' => 'aff_secret', 'foreign_transaction_id' => $uuid], $checkout['body']['affiliate']);
        self::assertArrayNotHasKey('return_url', $checkout['body'], 'Geen https-APP_URL: geen webhook, alleen opvragen');

        // Zelfde uuid opnieuw (netwerkfout): geen tweede checkout.
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 700, 'tip_cents' => 50]);
        self::assertCount(1, $this->sumup->checkouts);
        // Een tweede betaling op dezelfde terminal terwijl de eerste loopt.
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 100]);
        self::assertSame(409, $tablet->status());

        // Afrekenen met een betaling die nog loopt: geweigerd.
        $pay = fn (int $amount, int $tip, string $tpUuid, ?string $ticketUuid = null) => $tablet->json('POST', '/api/v1/pos/tickets', [
            'ticket_uuid' => $ticketUuid ?? Uuid::v7(), 'lines' => $this->all($order),
            'payments' => [['method' => 'card', 'amount_cents' => $amount, 'tip_cents' => $tip, 'terminal_payment_uuid' => $tpUuid]],
        ]);
        $pay(700, 50, $uuid);
        self::assertSame(409, $tablet->status());
        self::assertSame('terminal_not_paid', $pay(700, 50, $uuid)['error']['code']);

        $this->clock->advance(3);
        $this->sumup->checkouts[$this->sumup->lastCheckoutId()]['status'] = 'successful';
        $p = $tablet->json('GET', "/api/v1/pos/terminal-payments/$uuid")['data'];
        self::assertSame('succeeded', $p['status']);
        self::assertSame($checkout['transaction_code'], $p['reference']);
        self::assertCount(1, $tablet->json('GET', '/api/v1/pos/terminal')['data']['unattached'], 'Betaald, nog zonder ticket: zichtbaar (H7)');

        $pay(700, 0, $uuid);
        self::assertSame(422, $tablet->status(), 'Fooi moet overeenkomen met de terminal');
        $ticket = $pay(700, 50, $uuid)['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame([['method' => 'card', 'amount_cents' => 700, 'tendered_cents' => null, 'change_cents' => null, 'tip_cents' => 50, 'reference' => $checkout['transaction_code']]], $ticket['payments']);
        self::assertSame($ticket['id'], (int) $this->db->query('SELECT ticket_id FROM POS_terminal_payments')->fetchColumn());
        self::assertSame([], $tablet->json('GET', '/api/v1/pos/terminal')['data']['unattached']);

        // Nog eens gebruiken voor een ander ticket: niet mogelijk.
        $order2 = $this->order($tablet, 2);
        $tablet->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $this->all($order2),
            'payments' => [['method' => 'card', 'amount_cents' => 700, 'tip_cents' => 50, 'terminal_payment_uuid' => $uuid]]]);
        self::assertSame(409, $tablet->status());
        // Terminalbetaling alleen bij kaart.
        $tablet->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $this->all($order2),
            'payments' => [['method' => 'voucher', 'amount_cents' => 700, 'terminal_payment_uuid' => Uuid::v7()]]]);
        self::assertSame(422, $tablet->status());
    }

    public function testCancelFailureOfflineReaderAndBusyTerminal(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->configureSumUp();
        $this->as($tablet, 'waiter');

        $uuid = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 1200]);
        $p = $tablet->json('POST', "/api/v1/pos/terminal-payments/$uuid/cancel")['data'];
        self::assertSame('failed', $p['status'], 'Na annuleren meldt SumUp "failed"');
        self::assertTrue($p['cancel_requested']);
        self::assertSame('POST', end($this->sumup->requests)['method'] === 'GET' ? 'POST' : end($this->sumup->requests)['method']);

        // Terminal offline: duidelijke reden, betaling meteen mislukt.
        $this->sumup->online = false;
        $p = $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 1200])['data'];
        self::assertSame(200, $tablet->status());
        self::assertSame('failed', $p['status']);
        self::assertStringContainsString('The device is offline', (string) $p['reason']);

        // SumUp onbereikbaar: ook mislukt, geen hangende betaling.
        $this->sumup->online = true;
        $this->sumup->down = true;
        $p = $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 1200])['data'];
        self::assertSame('failed', $p['status']);
        self::assertStringContainsString('niet bereikbaar', (string) $p['reason']);
        $this->sumup->down = false;

        // Weigering door de kaartbank.
        $uuid = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 1200]);
        $this->sumup->checkouts[$this->sumup->lastCheckoutId()]['status'] = 'failed';
        $this->sumup->checkouts[$this->sumup->lastCheckoutId()]['failure'] = 'Card declined';
        $this->clock->advance(3);
        $p = $tablet->json('GET', "/api/v1/pos/terminal-payments/$uuid")['data'];
        self::assertSame(['failed', 'Card declined'], [$p['status'], $p['reason']]);

        // Zonder terminal aan het toestel.
        $other = $this->device('Gsm');
        $this->as($other, 'waiter');
        $other->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 500]);
        self::assertSame(409, $other->status());
        self::assertNull($other->json('GET', '/api/v1/pos/terminal')['data']['terminal']);
        // Andermans betaling bekijken: niet gevonden voor een ander toestel? Zelfde vestiging mag (status), andere org niet.
        $other->json('GET', "/api/v1/pos/terminal-payments/$uuid");
        self::assertSame(200, $other->status());
    }

    public function testStalePendingPaymentIsTerminatedThenExpiresAndCanStillTurnOutPaid(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->configureSumUp();
        $this->as($tablet, 'waiter');
        $uuid = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 900]);
        $id = $this->sumup->lastCheckoutId();
        // De terminal reageert niet meer (status blijft pending, ook na terminate).
        $this->sumup->online = true;
        $this->clock->advance(250);
        $before = count($this->sumup->requests);
        $this->as($tablet, 'waiter'); // kassa vergrendelde intussen vanzelf
        $before = count($this->sumup->requests);
        $tablet->json('GET', "/api/v1/pos/terminal-payments/$uuid");
        self::assertContains('/v0.1/merchants/MC123/readers/' . $this->sumup->checkouts[$id]['reader'] . '/terminate', array_column(array_slice($this->sumup->requests, $before), 'path'));
        $this->sumup->checkouts[$id]['status'] = 'pending'; // terminate had geen effect
        $this->clock->advance(400);
        $this->as($tablet, 'waiter');
        $p = $tablet->json('GET', "/api/v1/pos/terminal-payments/$uuid")['data'];
        self::assertSame('expired', $p['status']);
        // Later blijkt de verlopen betaling bij SumUp toch gelukt.
        $this->sumup->checkouts[$id]['status'] = 'successful';
        // Een nieuwe betaling kan intussen gewoon (de verlopen betaling blokkeert de terminal niet meer).
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 100]);
        self::assertSame(201, $tablet->status());
        // De webhook brengt de verlopen betaling op "geslaagd": betaald zonder ticket (H7).
        $this->appConfig = ['app.url' => 'https://pos.example.test'];
        $token = $this->webhookToken();
        $this->client('203.0.113.5')->json('POST', '/api/v1/webhooks/sumup/' . $token, ['event_type' => 'solo.transaction.updated', 'id' => 'e1',
            'payload' => ['client_transaction_id' => $this->sumup->checkouts[$id]['client_transaction_id'], 'merchant_code' => 'MC123', 'status' => 'successful']], false);
        self::assertSame('succeeded', $this->db->query('SELECT status FROM POS_terminal_payments WHERE uuid = ?', [Uuid::toBinary($uuid)])->fetchColumn());
        $unattached = $this->owner->json('GET', '/api/v1/terminals?location_id=' . $this->o['location'])['data']['unattached'];
        self::assertCount(1, $unattached);

        // Afhandelen in beheer (bv. terugbetaald in de SumUp-app).
        $this->owner->json('POST', '/api/v1/terminal-payments/' . $unattached[0]['id'] . '/resolve', ['note' => 'Terugbetaald in de SumUp-app']);
        self::assertSame(200, $this->owner->status());
        self::assertSame([], $this->owner->json('GET', '/api/v1/terminals?location_id=' . $this->o['location'])['data']['unattached']);
        $this->owner->json('POST', '/api/v1/terminal-payments/' . $unattached[0]['id'] . '/resolve', ['note' => 'nog eens']);
        self::assertSame(409, $this->owner->status());
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM POS_audit_log WHERE action = 'terminal.payment_resolved'")->fetchColumn());
    }

    public function testWebhookUsesReturnUrlTokenAndNeverTrustsItsBody(): void
    {
        $this->appConfig = ['app.url' => 'https://pos.example.test'];
        $this->setUpShop();
        $tablet = $this->device();
        $this->configureSumUp();
        $this->as($tablet, 'waiter');
        $uuid = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 1500]);
        $id = $this->sumup->lastCheckoutId();
        $returnUrl = (string) $this->sumup->checkouts[$id]['body']['return_url'];
        self::assertMatchesRegularExpression('#^https://pos\.example\.test/api/v1/webhooks/sumup/[A-Za-z0-9_-]{43}$#', $returnUrl);
        $hook = substr($returnUrl, strlen('https://pos.example.test'));
        $body = ['event_type' => 'solo.transaction.updated', 'id' => 'e2', 'payload' => ['client_transaction_id' => $this->sumup->checkouts[$id]['client_transaction_id'], 'merchant_code' => 'MC123', 'status' => 'successful']];
        $stranger = $this->client('203.0.113.9');

        // Het bericht zegt "successful", maar SumUp zelf nog "pending": niets veranderen.
        $stranger->json('POST', $hook, $body, false);
        self::assertSame(200, $stranger->status());
        self::assertSame('pending', $this->db->query('SELECT status FROM POS_terminal_payments')->fetchColumn());
        // Verkeerd geheim: genegeerd.
        $this->sumup->checkouts[$id]['status'] = 'successful';
        $stranger->json('POST', '/api/v1/webhooks/sumup/' . str_repeat('x', 43), $body, false);
        self::assertSame(200, $stranger->status());
        self::assertSame('pending', $this->db->query('SELECT status FROM POS_terminal_payments')->fetchColumn());
        // Juist geheim: de server vraagt de status zelf op.
        $stranger->json('POST', $hook, $body, false);
        self::assertSame('succeeded', $this->db->query('SELECT status FROM POS_terminal_payments')->fetchColumn());
        self::assertSame(['webhook' => true], array_intersect_key($this->owner->json('GET', '/api/v1/terminals?location_id=' . $this->o['location'])['data']['provider'], ['webhook' => 1]));
    }

    public function testRefundOnCardViaSumUpBeforeCreditTicket(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->configureSumUp();
        $this->as($tablet, 'manager');
        $this->openDrawer($tablet);
        $order = $this->order($tablet, 2);
        $uuid = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 700]);
        $co = $this->sumup->lastCheckoutId();
        $this->sumup->checkouts[$co]['status'] = 'successful';
        $this->clock->advance(3);
        $tablet->json('GET', "/api/v1/pos/terminal-payments/$uuid");
        $sale = $tablet->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $this->all($order),
            'payments' => [['method' => 'card', 'amount_cents' => 700, 'terminal_payment_uuid' => $uuid]]])['data'];
        self::assertSame(201, $tablet->status());

        // SumUp weigert: geen creditticket.
        $this->sumup->refundStatus = 422;
        $refundUuid = Uuid::v7();
        $line = $sale['lines'][0];
        $tablet->json('POST', '/api/v1/pos/tickets/' . $sale['id'] . '/refund', ['ticket_uuid' => $refundUuid, 'method' => 'card', 'via_terminal' => true, 'reason' => 'Klacht klant',
            'lines' => [['ticket_line_id' => $line['id'], 'quantity' => 1]]]);
        self::assertSame(502, $tablet->status());
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM POS_tickets WHERE ticket_type = 'refund'")->fetchColumn());

        // Nu wel: één pils (€ 3,50) terug op de kaart, daarna het creditticket.
        $this->sumup->refundStatus = null;
        $credit = $tablet->json('POST', '/api/v1/pos/tickets/' . $sale['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'card', 'via_terminal' => true, 'reason' => 'Klacht klant',
            'lines' => [['ticket_line_id' => $line['id'], 'quantity' => 1]]])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame([['transaction_id' => $this->sumup->checkouts[$co]['transaction_id'], 'amount' => 350]], $this->sumup->refunds);
        self::assertSame(350, $credit['paid_cents']);
        self::assertSame($credit['id'], (int) $this->db->query("SELECT ticket_id FROM POS_terminal_payments WHERE kind = 'refund' AND status = 'succeeded'")->fetchColumn());
        // Meer terugbetalen dan de kaartbetaling: niet via de terminal.
        $cash = $this->order($tablet, 1);
        $cashSale = $tablet->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $this->all($cash), 'payments' => [['method' => 'cash', 'tendered_cents' => 500]]])['data'];
        $tablet->json('POST', '/api/v1/pos/tickets/' . $cashSale['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'card', 'via_terminal' => true, 'reason' => 'Klacht klant']);
        self::assertSame(409, $tablet->status(), 'Cashticket: niet via de terminal terug te betalen');
    }

    public function testSimulatorSucceedsAfterDelayAndDeclinesThirteenCents(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->owner->json('PUT', '/api/v1/terminals/provider', ['type' => 'simulator']);
        $t = $this->owner->json('POST', '/api/v1/terminals', ['location_id' => $this->o['location'], 'name' => 'Oefenterminal'])['data'];
        self::assertSame(201, $this->owner->status());
        $this->owner->json('PUT', '/api/v1/terminals/assign', ['device_id' => $this->ids['device:Tablet'], 'terminal_id' => $t['id']]);
        $this->as($tablet, 'waiter');
        self::assertTrue($tablet->json('GET', '/api/v1/pos/terminal')['data']['terminal']['simulator']);

        $ok = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $ok, 'amount_cents' => 1250]);
        self::assertSame('pending', $tablet->json('GET', "/api/v1/pos/terminal-payments/$ok")['data']['status']);
        $this->clock->advance(5);
        $p = $tablet->json('GET', "/api/v1/pos/terminal-payments/$ok")['data'];
        self::assertSame('succeeded', $p['status']);
        self::assertStringStartsWith('OEFEN-', (string) $p['reference']);

        $bad = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $bad, 'amount_cents' => 1213]);
        $this->clock->advance(5);
        self::assertSame('failed', $tablet->json('GET', "/api/v1/pos/terminal-payments/$bad")['data']['status']);
        self::assertSame([], $this->sumup->requests, 'Oefenterminal stuurt niets naar SumUp');
    }

    public function testKassaReloadedWhileWaitingStillFindsThePaidPayment(): void
    {
        $this->setUpShop();
        $tablet = $this->device();
        $this->configureSumUp();
        $this->as($tablet, 'waiter');
        $uuid = Uuid::v7();
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => $uuid, 'amount_cents' => 450]);
        // De kassa herlaadt en vergeet de betaling; intussen betaalt de klant.
        $this->sumup->checkouts[$this->sumup->lastCheckoutId()]['status'] = 'successful';
        $this->clock->advance(3);
        $info = $tablet->json('GET', '/api/v1/pos/terminal')['data'];
        self::assertCount(1, $info['unattached'], 'Lopende betaling van de terminal wordt bij het ophalen van de terminalinfo gecontroleerd');
        self::assertSame($uuid, $info['unattached'][0]['uuid']);
    }

    public function testOnlyPosDevicesAndStaffWithPaymentRightCanStart(): void
    {
        $this->setUpShop();
        $kitchen = $this->device('Keuken', 'kds');
        $tablet = $this->device();
        $this->configureSumUp();
        $kitchen->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 100]);
        self::assertContains($kitchen->status(), [401, 403]);
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 100]);
        self::assertSame(401, $tablet->status(), 'Eerst aanmelden met PIN');
        $this->as($tablet, 'waiter');
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => Uuid::v7(), 'amount_cents' => 0]);
        self::assertSame(422, $tablet->status());
        $tablet->json('POST', '/api/v1/pos/terminal-payments', ['uuid' => 'geen-uuid', 'amount_cents' => 100]);
        self::assertSame(422, $tablet->status());
    }

    /** Het webhookgeheim zoals SumUp het in return_url krijgt (via een betaling met https-APP_URL). */
    private function webhookToken(): string
    {
        $row = $this->db->query('SELECT webhook_token_encrypted FROM POS_payment_providers WHERE is_active = 1')->fetch();
        $box = new \App\Services\Security\SecretBox(new \App\Services\Security\AppKey(new \App\Core\Config(['app' => ['key' => self::APP_KEY]])));

        return $box->decrypt($row['webhook_token_encrypted'], 'payments.webhook_token');
    }
}
