<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\TestClient;

/**
 * Sprint 16 (V6): printen zonder pc via Epson Server Direct Print, met een nagebootste printer.
 */
final class DirectPrintTest extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    protected function setUp(): void
    {
        parent::setUp();
        $this->appConfig = ['app.url' => 'https://app.example.test'];
        $this->o = $this->bootstrapOrganization('Café Direct');
        $this->owner = $this->login('eigenaar@example.test');
    }

    /** @return array{id: int, token: string} */
    private function directPrinter(string $name = 'Toog'): array
    {
        $r = $this->owner->json('POST', '/api/v1/printers', ['location_id' => $this->o['location'], 'name' => $name, 'driver' => 'epson_sdp', 'paper_width_mm' => 80])['data'];
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());
        self::assertStringStartsWith('https://app.example.test/api/v1/print/sdp/E', $r['sdp_url']);

        return ['id' => $r['id'], 'token' => substr($r['sdp_url'], strlen('https://app.example.test/api/v1/print/sdp/'))];
    }

    /** De printer roept aan (zoals een Epson met Server Direct Print). */
    private function printer(string $token, array $form, string $ip = '198.51.100.200'): string
    {
        $c = $this->client($ip);
        $c->json('POST', '/api/v1/print/sdp/' . $token, $form, false);

        return (string) $c->last->content() . '|' . $c->status();
    }

    public function testPrinterFetchesJobsAndReportsResults(): void
    {
        $p = $this->directPrinter();
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_printers WHERE sdp_token_hash = ?', [$p['token']])->fetchColumn(), 'Alleen de hash bewaard');
        self::assertSame(['epson_sdp', null, null], array_values($this->db->query('SELECT driver, address, bridge_device_id FROM POS_printers WHERE id = ?', [$p['id']])->fetch(\PDO::FETCH_NUM)));

        // Niets te doen: leeg antwoord; de printer is nu "gezien".
        self::assertSame('|200', $this->printer($p['token'], ['ConnectionType' => 'GetRequest', 'ID' => 'toog', 'Name' => 'TM-m30III']));
        self::assertNotNull($this->db->query('SELECT last_seen_at FROM POS_printers WHERE id = ?', [$p['id']])->fetchColumn());

        // Testbon: de printer krijgt hem als ePOS-Print-XML met de ESC/POS-bytes in hex.
        $job = $this->owner->json('POST', "/api/v1/printers/{$p['id']}/test")['data'];
        [$xml, $status] = explode('|', $this->printer($p['token'], ['ConnectionType' => 'GetRequest']));
        self::assertSame('200', $status);
        $doc = simplexml_load_string($xml);
        self::assertSame('PrintRequestInfo', $doc->getName());
        $jobId = (int) $doc->ePOSPrint->Parameter->printjobid;
        self::assertGreaterThan(0, $jobId);
        $bytes = (string) hex2bin((string) ($doc->xpath('//*[local-name()="command"]')[0] ?? ''));
        self::assertStringContainsString('TESTBON', strtoupper($bytes));
        self::assertSame('claimed', $this->db->query('SELECT status FROM POS_print_jobs WHERE id = ?', [$jobId])->fetchColumn());
        self::assertSame('|200', $this->printer($p['token'], ['ConnectionType' => 'GetRequest']), 'Geclaimde bon niet twee keer');

        // Mislukt (bv. papier op): opnieuw in de wachtrij, met oplopende wachttijd.
        $fail = '<PrintResponseInfo Version="2.00"><ePOSPrint><Parameter><devid>local_printer</devid><printjobid>' . $jobId . '</printjobid></Parameter>'
            . '<PrintResponse><response success="false" code="EPTR_REC_EMPTY" status="0" battery="0"/></PrintResponse></ePOSPrint></PrintResponseInfo>';
        $this->printer($p['token'], ['ConnectionType' => 'SetResponse', 'ResponseFile' => $fail]);
        self::assertSame(['pending', 'Printer meldt: EPTR_REC_EMPTY'], array_values($this->db->query('SELECT status, error FROM POS_print_jobs WHERE id = ?', [$jobId])->fetch(\PDO::FETCH_NUM)));
        $this->clock->advance(6);
        [$xml] = explode('|', $this->printer($p['token'], ['ConnectionType' => 'GetRequest']));
        self::assertSame($jobId, (int) simplexml_load_string($xml)->ePOSPrint->Parameter->printjobid, 'Na de wachttijd opnieuw');
        $ok = str_replace(['success="false"', 'EPTR_REC_EMPTY'], ['success="true"', ''], $fail);
        $this->printer($p['token'], ['ConnectionType' => 'SetResponse', 'ResponseFile' => $ok]);
        self::assertSame('printed', $this->db->query('SELECT status FROM POS_print_jobs WHERE id = ?', [$jobId])->fetchColumn());
        self::assertSame((int) $job['job_id'] ?: $jobId, $jobId);

        // Een andere printer kan andermans bon niet bevestigen; rommel in ResponseFile wordt genegeerd.
        $other = $this->directPrinter('Keuken');
        $job2 = $this->owner->json('POST', "/api/v1/printers/{$p['id']}/test")['data'];
        [$xml] = explode('|', $this->printer($p['token'], ['ConnectionType' => 'GetRequest']));
        $id2 = (int) simplexml_load_string($xml)->ePOSPrint->Parameter->printjobid;
        $this->printer($other['token'], ['ConnectionType' => 'SetResponse', 'ResponseFile' => str_replace((string) $jobId, (string) $id2, $ok)]);
        $this->printer($other['token'], ['ConnectionType' => 'SetResponse', 'ResponseFile' => '<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>']);
        self::assertSame('claimed', $this->db->query('SELECT status FROM POS_print_jobs WHERE id = ?', [$id2])->fetchColumn());
        self::assertNotNull($job2);
    }

    public function testKeysAreSecretReplaceableAndGuessingIsLimited(): void
    {
        $p = $this->directPrinter();
        // Nieuwe sleutel: de oude werkt niet meer.
        $url = $this->owner->json('POST', "/api/v1/printers/{$p['id']}/direct-token")['data']['sdp_url'];
        self::assertStringEndsWith('|404', $this->printer($p['token'], ['ConnectionType' => 'GetRequest']));
        $new = substr($url, strlen('https://app.example.test/api/v1/print/sdp/'));
        self::assertSame('|200', $this->printer($new, ['ConnectionType' => 'GetRequest']));

        // Terug naar de print-bridge: geen sleutel meer.
        $bridgeCode = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Bridge', 'type' => 'print_bridge'])['data']['pairing_code'];
        $b = $this->client('192.0.2.201');
        $b->json('POST', '/api/v1/device/pair', ['code' => $bridgeCode]);
        $bridgeId = (int) $this->db->query("SELECT id FROM POS_devices WHERE type = 'print_bridge'")->fetchColumn();
        $this->owner->json('PUT', "/api/v1/printers/{$p['id']}", ['name' => 'Toog', 'driver' => 'bridge', 'transport' => 'raw', 'address' => '192.168.1.50', 'bridge_device_id' => $bridgeId, 'paper_width_mm' => 80]);
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertStringEndsWith('|404', $this->printer($new, ['ConnectionType' => 'GetRequest']));
        $this->owner->json('POST', "/api/v1/printers/{$p['id']}/direct-token");
        self::assertSame(409, $this->owner->status());

        // Raden: na 20 foute sleutels geblokkeerd per IP-adres.
        for ($i = 0; $i < 20; $i++) {
            $this->printer('E' . str_repeat('x', 31) . $i, ['ConnectionType' => 'GetRequest'], '203.0.113.99');
        }
        self::assertStringEndsWith('|429', $this->printer('E' . str_repeat('y', 32), ['ConnectionType' => 'GetRequest'], '203.0.113.99'));

        // Een andere vereniging kan geen sleutel maken voor deze printer.
        $this->bootstrapOrganization('Café Ander', 'ander@example.test');
        $other = $this->login('ander@example.test');
        $other->json('POST', "/api/v1/printers/{$p['id']}/direct-token");
        self::assertSame(404, $other->status());
    }
}
