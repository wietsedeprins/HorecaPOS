<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use App\Modules\Printing\PrintRepository;
use Tests\Support\TestClient;

/**
 * Sprint 5: printers, routering, printjobs, print-bridge (claim/bevestiging/termijn/reserveprinter),
 * kastickets en lade, annuleringsbon, rechten en tenant-isolatie.
 */
final class PrintingApiTest extends ApiTestCase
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
        $this->ids['bar'] = (int) $areas['Bar'];
        $this->ids['kitchen'] = (int) $areas['Keuken'];
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Kaart'])['data']['id'];
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $this->ids['bar'], 'name' => 'Pils',
            'tax_label_eat_in' => 'D', 'tax_label_take_away' => 'D', 'variants' => [['price_cents' => 330]]]);
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $this->ids['kitchen'], 'name' => 'Croque',
            'tax_label_eat_in' => 'D', 'tax_label_take_away' => 'D', 'variants' => [['price_cents' => 1150]]]);
        $variants = $this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $this->ids['pils'] = (int) $variants['Pils'];
        $this->ids['croque'] = (int) $variants['Croque'];
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 3]);
        $this->ids['t1'] = (int) $this->db->query("SELECT id FROM POS_tables WHERE name = '1'")->fetchColumn();
        $this->ids['waiter'] = $this->createUser($org, $this->o['location'], 'waiter', 'Sarah', null, '4826');
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Mia', null, '593712');
    }

    /** @return array{0: TestClient, 1: int} */
    private function pair(string $type, string $name, string $ip): array
    {
        $created = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => $name, 'type' => $type])['data'];
        $client = $this->client($ip);
        $client->json('POST', '/api/v1/device/pair', ['code' => $created['pairing_code']]);
        self::assertSame(200, $client->status());

        return [$client, (int) $created['device_id']];
    }

    /** @return array<string, mixed> */
    private function printer(string $name, string $address, int $bridgeId, array $extra = []): array
    {
        $body = $this->owner->json('POST', '/api/v1/printers', ['location_id' => $this->o['location'], 'name' => $name, 'transport' => 'raw', 'address' => $address,
            'bridge_device_id' => $bridgeId, 'paper_width_mm' => 58] + $extra);
        self::assertSame(201, $this->owner->status(), json_encode($body));

        return $body['data'];
    }

    /** @return array<string, mixed> */
    private function poll(TestClient $bridge, array $printers = []): array
    {
        $body = $bridge->json('POST', '/api/v1/print/bridge/poll', ['printers' => $printers]);
        self::assertSame(200, $bridge->status(), json_encode($body));

        return $body['data'];
    }

    private function as(TestClient $device, string $who): void
    {
        $device->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids[$who], 'pin' => $who === 'waiter' ? '4826' : '593712']);
        self::assertSame(200, $device->status());
    }

    /** Volledige opstelling: bridge, printers Toog (lade) en Keuken (reserve = Toog), routes. @return array{0: TestClient, 1: TestClient} */
    private function setUpPrinting(): array
    {
        $this->setUpShop();
        [$bridge, $bridgeId] = $this->pair('print_bridge', 'Print-bridge pc', '192.0.2.90');
        $this->ids['bridge'] = $bridgeId;
        [$tablet, $tabletId] = $this->pair('tablet', 'Kassa toog', '192.0.2.91');
        $this->ids['tablet'] = $tabletId;
        $this->ids['p_toog'] = $this->printer('Toog TM-P20', '192.168.1.50', $bridgeId, ['has_drawer' => true])['id'];
        $this->ids['p_keuken'] = $this->printer('Keuken TM-P20', '192.168.1.51:9100', $bridgeId, ['fallback_printer_id' => $this->ids['p_toog']])['id'];
        $this->owner->json('PUT', '/api/v1/print-routes', ['production_area_id' => $this->ids['bar'], 'printer_id' => $this->ids['p_toog'], 'mode' => 'both']);
        self::assertSame(200, $this->owner->status());
        $this->owner->json('PUT', '/api/v1/print-routes', ['production_area_id' => $this->ids['kitchen'], 'printer_id' => $this->ids['p_keuken'], 'mode' => 'printer']);
        $this->owner->json('PUT', '/api/v1/print-routes', ['device_id' => $tabletId, 'printer_id' => $this->ids['p_toog'], 'mode' => 'manual']);

        return [$bridge, $tablet];
    }

    /** @return array<string, mixed> bestelling aan tafel 1 */
    private function order(TestClient $tablet, array $lines): array
    {
        $order = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids['t1']], 'lines' => $lines])['data'];
        self::assertSame(201, $tablet->status());

        return $order;
    }

    // ---------------------------------------------------------------- tests

    public function testPrinterAdminValidatesAddressBridgeAndRights(): void
    {
        $this->setUpShop();
        [, $bridgeId] = $this->pair('print_bridge', 'Bridge', '192.0.2.90');
        [, $tabletId] = $this->pair('tablet', 'Tablet', '192.0.2.91');
        foreach (['8.8.8.8', 'pos.omewiet.be', 'http://192.168.1.50', '127.0.0.1'] as $bad) {
            $body = $this->owner->json('POST', '/api/v1/printers', ['location_id' => $this->o['location'], 'name' => 'X', 'transport' => 'raw', 'address' => $bad, 'paper_width_mm' => 58]);
            self::assertSame(422, $this->owner->status(), $bad);
            self::assertArrayHasKey('address', $body['error']['fields']);
        }
        $this->owner->json('POST', '/api/v1/printers', ['location_id' => $this->o['location'], 'name' => 'X', 'transport' => 'raw', 'address' => '192.168.1.50', 'paper_width_mm' => 58, 'bridge_device_id' => $tabletId]);
        self::assertSame(422, $this->owner->status(), 'Een tablet is geen print-bridge');
        $this->owner->json('POST', '/api/v1/printers', ['location_id' => $this->o['location'], 'name' => 'X', 'transport' => 'raw', 'address' => '192.168.1.50', 'paper_width_mm' => 70]);
        self::assertSame(422, $this->owner->status(), '58 of 80 mm');
        $p = $this->printer('Toog', '192.168.1.50', $bridgeId);
        $this->owner->json('PUT', '/api/v1/print-routes', ['production_area_id' => $this->ids['bar'], 'mode' => 'printer']);
        self::assertSame(422, $this->owner->status(), 'Modus printer vraagt een printer');
        $this->owner->json('PUT', '/api/v1/print-routes', ['device_id' => $bridgeId, 'printer_id' => $p['id'], 'mode' => 'auto']);
        self::assertSame(422, $this->owner->status(), 'Bonprinter alleen voor kassa/tablet/handheld');
        $test = $this->owner->json('POST', "/api/v1/printers/{$p['id']}/test")['data'];
        self::assertSame(201, $this->owner->status());
        self::assertSame('test', $this->db->query('SELECT type FROM POS_print_jobs WHERE id = ?', [$test['job_id']])->fetchColumn());
        self::assertContains('printer.created', $this->auditActions($this->o['org']));

        $index = $this->owner->json('GET', '/api/v1/printers?location_id=' . $this->o['location'])['data'];
        self::assertSame(['Toog'], array_column($index['printers'], 'name'));

        // Bediening (geen printers.manage) kan niets in beheer; zonder back-office-toegang zelfs niet aanmelden.
        $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Manager', 'manager@example.test', null, true);
        $manager = $this->login('manager@example.test');
        $manager->json('GET', '/api/v1/printers?location_id=' . $this->o['location']);
        self::assertSame(200, $manager->status(), 'Manager heeft printers.manage');
        $other = $this->bootstrapOrganization('Andere Zaak', 'ander@example.test');
        $foreign = $this->login('ander@example.test');
        $foreign->json('GET', '/api/v1/printers?location_id=' . $this->o['location']);
        self::assertSame(403, $foreign->status());
        $foreign->json('POST', "/api/v1/printers/{$p['id']}/test");
        self::assertSame(404, $foreign->status());
        self::assertNotNull($other);
    }

    public function testSendCreatesKitchenTicketsPerAreaAndBridgeClaimsAndConfirms(): void
    {
        [$bridge, $tablet] = $this->setUpPrinting();
        $this->as($tablet, 'waiter');
        $this->order($tablet, [['variant_id' => $this->ids['pils'], 'quantity' => 2], ['variant_id' => $this->ids['croque'], 'quantity' => 1, 'note' => 'zonder ham']]);
        $jobs = array_map(static fn (array $r): array => [(int) $r[0], $r[1], $r[2]], $this->db->query('SELECT printer_id, type, status FROM POS_print_jobs ORDER BY id')->fetchAll(\PDO::FETCH_NUM));
        self::assertSame([[$this->ids['p_toog'], 'kitchen', 'pending'], [$this->ids['p_keuken'], 'kitchen', 'pending']], $jobs, 'Eén bon per afdeling');

        $data = $this->poll($bridge);
        self::assertCount(2, $data['printers']);
        self::assertCount(2, $data['jobs']);
        $croque = base64_decode($data['jobs'][1]['content']);
        self::assertStringContainsString("TAFEL 1\n", $croque);
        self::assertStringContainsString('1x Croque', $croque);
        self::assertStringContainsString('! zonder ham', $croque);
        self::assertStringContainsString('Bediend door Sarah', $croque);
        self::assertSame(['192.168.1.51:9100', 'raw', 1], [$data['jobs'][1]['address'], $data['jobs'][1]['transport'], $data['jobs'][1]['attempt']]);
        self::assertSame([], $this->poll($bridge)['jobs'], 'Geclaimde jobs komen niet dubbel');

        $bridge->json('POST', "/api/v1/print/bridge/jobs/{$data['jobs'][0]['id']}/result", ['status' => 'printed']);
        self::assertSame(200, $bridge->status());
        $bridge->json('POST', "/api/v1/print/bridge/jobs/{$data['jobs'][0]['id']}/result", ['status' => 'printed']);
        self::assertSame(200, $bridge->status(), 'Dubbele bevestiging is onschadelijk');
        self::assertSame('printed', $this->db->query('SELECT status FROM POS_print_jobs WHERE id = ?', [$data['jobs'][0]['id']])->fetchColumn());
        self::assertNotNull($this->db->query('SELECT last_seen_at FROM POS_printers WHERE id = ?', [$this->ids['p_toog']])->fetchColumn());

        // Geen bevestiging binnen 30 s → opnieuw in de wachtrij (minstens één keer geprint).
        $this->clock->advance(31);
        $again = $this->poll($bridge)['jobs'];
        self::assertSame([[$data['jobs'][1]['id'], 2]], array_map(static fn (array $j): array => [$j['id'], $j['attempt']], $again));

        // Een mislukte poging blijft wachten (eerst 10 s), de kassa meldt het probleem.
        $bridge->json('POST', "/api/v1/print/bridge/jobs/{$data['jobs'][1]['id']}/result", ['status' => 'failed', 'error' => 'Printer niet bereikbaar (Connection refused)']);
        self::assertSame([], $this->poll($bridge)['jobs'], 'Niet meteen opnieuw (wachttijd)');
        self::assertSame('pending', $this->db->query('SELECT status FROM POS_print_jobs WHERE id = ?', [$data['jobs'][1]['id']])->fetchColumn(), 'Mislukt: opnieuw proberen');
        $bridge->json('POST', "/api/v1/print/bridge/jobs/{$data['jobs'][1]['id']}/result", ['status' => 'failed']);
        self::assertSame(409, $bridge->status(), 'Resultaat voor een job die niet (meer) geclaimd is: geweigerd');
        $this->clock->advance(25);
        $problems = $tablet->json('GET', '/api/v1/pos/printers/status')['data']['problems'];
        self::assertSame(['Keuken TM-P20'], array_column($problems, 'name'));
        self::assertStringContainsString('niet bereikbaar', (string) $problems[0]['error']);
    }

    public function testStuckJobMovesToFallbackPrinterAfterTwoMinutes(): void
    {
        [$bridge, $tablet] = $this->setUpPrinting();
        $this->as($tablet, 'waiter');
        $this->order($tablet, [['variant_id' => $this->ids['croque'], 'quantity' => 1]]);
        // De bridge ziet de toogprinter wel, de keukenprinter niet.
        $this->poll($bridge, [$this->ids['p_toog'] => ['ok' => true], $this->ids['p_keuken'] => ['ok' => false, 'error' => 'timeout']]);
        $first = $this->db->query('SELECT id FROM POS_print_jobs')->fetchColumn();
        $bridge->json('POST', "/api/v1/print/bridge/jobs/$first/result", ['status' => 'failed', 'error' => 'timeout']);
        $this->clock->advance(121);
        $this->poll($bridge, [$this->ids['p_toog'] => ['ok' => true]]);
        self::assertSame([$this->ids['p_toog'], $this->ids['p_keuken']],
            array_map('intval', $this->db->query('SELECT printer_id, original_printer_id FROM POS_print_jobs WHERE id = ?', [$first])->fetch(\PDO::FETCH_NUM)),
            'Uitgeweken naar de reserveprinter, oorsprong bewaard');
    }

    public function testReceiptPrintingDrawerAndCopies(): void
    {
        [$bridge, $tablet] = $this->setUpPrinting();
        $this->as($tablet, 'manager');
        $tablet->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $order = $this->order($tablet, [['variant_id' => $this->ids['pils'], 'quantity' => 1]]);
        $this->db->query("UPDATE POS_print_jobs SET status = 'printed'");
        $line = $order['sends'][0]['lines'][0];

        // Manueel (standaard, F5): cashbetaling opent alleen de lade.
        $ticket = $tablet->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => [['order_line_id' => $line['id'], 'quantity' => 1]], 'payments' => [['method' => 'cash', 'tendered_cents' => 500]]])['data'];
        self::assertSame(201, $tablet->status());
        self::assertSame(['printed' => false, 'drawer' => true], $ticket['print']);
        $drawer = $this->db->query("SELECT content FROM POS_print_jobs WHERE type = 'drawer'")->fetchColumn();
        self::assertSame("\x1B@\x1Bt\x13\x1Bp\x00\x19\xFA", base64_decode($drawer));

        // Afdrukken op verzoek, en een kopie met audit.
        $tablet->json('POST', "/api/v1/pos/tickets/{$ticket['id']}/print");
        self::assertSame(201, $tablet->status());
        $tablet->json('POST', "/api/v1/pos/tickets/{$ticket['id']}/print", ['copy' => true]);
        $receipts = $this->db->query("SELECT content FROM POS_print_jobs WHERE type = 'receipt' ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN);
        self::assertStringNotContainsString('KOPIE', base64_decode($receipts[0]));
        self::assertStringContainsString('*** KOPIE ***', base64_decode($receipts[1]));
        self::assertStringContainsString('GEEN GELDIG BTW-KASTICKET', base64_decode($receipts[0]));
        self::assertContains('print.reprint', $this->auditActions($this->o['org']));

        // Automatisch: ticket met ladepuls in één job.
        $this->owner->json('PUT', '/api/v1/print-routes', ['device_id' => $this->ids['tablet'], 'printer_id' => $this->ids['p_toog'], 'mode' => 'auto']);
        $order2 = $this->order($tablet, [['variant_id' => $this->ids['pils'], 'quantity' => 1]]);
        $t2 = $tablet->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => [['order_line_id' => $order2['sends'][0]['lines'][0]['id'], 'quantity' => 1]], 'payments' => [['method' => 'cash']]])['data'];
        self::assertSame(['printed' => true, 'drawer' => true], $t2['print']);
        $last = base64_decode((string) $this->db->query("SELECT content FROM POS_print_jobs WHERE type = 'receipt' ORDER BY id DESC LIMIT 1")->fetchColumn());
        self::assertStringStartsWith("\x1B@\x1Bt\x13\x1Bp", $last, 'Lade opent bij het ticket');

        // Lade openen zonder verkoop → ladepuls; X-rapport afdrukken.
        $before = (int) $this->db->query("SELECT COUNT(*) FROM POS_print_jobs WHERE type = 'drawer'")->fetchColumn();
        $r = $tablet->json('POST', '/api/v1/pos/cash/movements', ['type' => 'no_sale', 'reason' => 'Wisselgeld'])['data'];
        self::assertTrue($r['drawer']);
        self::assertSame($before + 1, (int) $this->db->query("SELECT COUNT(*) FROM POS_print_jobs WHERE type = 'drawer'")->fetchColumn());
        $tablet->json('POST', '/api/v1/pos/reports/print', ['kind' => 'x']);
        self::assertSame(201, $tablet->status());
        self::assertStringContainsString('X-RAPPORT', base64_decode((string) $this->db->query("SELECT content FROM POS_print_jobs WHERE type = 'report'")->fetchColumn()));

        // Toestel zonder bonprinter: 409 (de kassa valt terug op de browser).
        [$other] = $this->pair('tablet', 'Tablet terras', '192.0.2.92');
        $this->as($other, 'manager');
        $body = $other->json('POST', "/api/v1/pos/tickets/{$ticket['id']}/print");
        self::assertSame([409, 'no_printer'], [$other->status(), $body['error']['code']]);
        self::assertNull($other->json('GET', '/api/v1/pos/printers/status')['data']['receipt_printer']);
        self::assertSame('Toog TM-P20', $tablet->json('GET', '/api/v1/pos/printers/status')['data']['receipt_printer']['name']);
        self::assertNotNull($bridge);
    }

    public function testVoidPrintsCancellationAndScreenModePrintsNothing(): void
    {
        [, $tablet] = $this->setUpPrinting();
        $this->as($tablet, 'manager');
        $order = $this->order($tablet, [['variant_id' => $this->ids['croque'], 'quantity' => 2]]);
        $tablet->json('POST', '/api/v1/pos/lines/' . $order['sends'][0]['lines'][0]['id'] . '/void', ['reason' => 'Klant vertrokken']);
        self::assertSame(200, $tablet->status());
        $void = base64_decode((string) $this->db->query("SELECT content FROM POS_print_jobs WHERE type = 'void'")->fetchColumn());
        self::assertStringContainsString("ANNULERING\n", $void);
        self::assertStringContainsString('-2x Croque', $void);
        self::assertStringContainsString('Reden: Klant vertrokken', $void);

        // Keukenbon opnieuw afdrukken (KOPIE), ook als de afdeling op "scherm" staat.
        $this->owner->json('PUT', '/api/v1/print-routes', ['production_area_id' => $this->ids['kitchen'], 'printer_id' => $this->ids['p_keuken'], 'mode' => 'screen']);
        $count = (int) $this->db->query('SELECT COUNT(*) FROM POS_print_jobs')->fetchColumn();
        $o2 = $tablet->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'],
            'lines' => [['variant_id' => $this->ids['croque'], 'quantity' => 1]]])['data'];
        self::assertSame($count, (int) $this->db->query('SELECT COUNT(*) FROM POS_print_jobs')->fetchColumn(), 'Modus scherm: geen bon');
        $tablet->json('POST', '/api/v1/pos/sends/' . $o2['sends'][0]['id'] . '/print');
        self::assertSame(201, $tablet->status());
        self::assertStringContainsString('KOPIE', base64_decode((string) $this->db->query('SELECT content FROM POS_print_jobs ORDER BY id DESC LIMIT 1')->fetchColumn()));
    }

    public function testBridgeIsolationRightsRetryAndRetention(): void
    {
        [$bridge, $tablet] = $this->setUpPrinting();
        $this->as($tablet, 'waiter');
        $this->order($tablet, [['variant_id' => $this->ids['pils'], 'quantity' => 1]]);

        // Een tablet is geen bridge.
        $tablet->json('POST', '/api/v1/print/bridge/poll', []);
        self::assertSame(403, $tablet->status());
        // Een bridge van een andere zaak krijgt niets en kan niets bevestigen.
        $other = $this->bootstrapOrganization('Andere Zaak', 'ander@example.test');
        $foreignOwner = $this->login('ander@example.test');
        $code = $foreignOwner->json('POST', '/api/v1/devices', ['location_id' => $other['location'], 'name' => 'B2', 'type' => 'print_bridge'])['data']['pairing_code'];
        $foreign = $this->client('192.0.2.99');
        $foreign->json('POST', '/api/v1/device/pair', ['code' => $code]);
        self::assertSame(['printers' => [], 'jobs' => []], array_intersect_key($this->poll($foreign), ['printers' => 1, 'jobs' => 1]));
        $job = (int) $this->db->query('SELECT id FROM POS_print_jobs')->fetchColumn();
        $foreign->json('POST', "/api/v1/print/bridge/jobs/$job/result", ['status' => 'printed']);
        self::assertSame(404, $foreign->status());
        $bridge->json('POST', "/api/v1/print/bridge/jobs/$job/result", ['status' => 'printed']);
        self::assertSame(409, $bridge->status(), 'Eerst claimen, dan bevestigen');

        // Na 10 mislukte pogingen: failed; Opnieuw zet ze terug.
        for ($i = 0; $i < 10; $i++) {
            $this->clock->advance(61); // wachttijd tussen pogingen
            $jobs = $this->poll($bridge)['jobs'];
            self::assertCount(1, $jobs);
            $bridge->json('POST', "/api/v1/print/bridge/jobs/{$jobs[0]['id']}/result", ['status' => 'failed', 'error' => 'papier op']);
        }
        self::assertSame('failed', $this->db->query('SELECT status FROM POS_print_jobs WHERE id = ?', [$job])->fetchColumn());
        self::assertSame([], $this->poll($bridge)['jobs']);
        $tablet->forgetCsrf(); // tijdsprong van 10 min: kassa vergrendelde en de sessie verliep
        $this->as($tablet, 'waiter');
        $problems = $tablet->json('GET', '/api/v1/pos/printers/status')['data']['problems'];
        self::assertSame(1, $problems[0]['failed']);
        $retried = $tablet->json('POST', "/api/v1/pos/printers/{$this->ids['p_toog']}/retry")['data'];
        self::assertSame(1, $retried['retried']);
        self::assertCount(1, $this->poll($bridge)['jobs']);

        // Bewaartermijn (F11): afgedrukte jobs ouder dan 14 dagen verdwijnen.
        $this->db->query("UPDATE POS_print_jobs SET status = 'printed', created_at = '2026-10-01 00:00:00'");
        self::assertSame(1, (new PrintRepository($this->db, $this->clock))->prune(14));
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_print_jobs')->fetchColumn());
    }
}
