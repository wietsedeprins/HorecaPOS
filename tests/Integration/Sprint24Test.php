<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 24: jaaroverzicht voor de penningmeester (boekjaar, minimumschema, export).
 */
final class Sprint24Test extends ApiTestCase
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
        $drinks = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $fees = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Bijdragen'])['data']['id'];
        $dep = $o->json('POST', '/api/v1/catalog/categories', ['name' => 'Waarborgen'])['data']['id'];
        $this->ids['cat_fees'] = (int) $fees;
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $dep, 'name' => 'Beker', 'is_deposit' => true, 'variants' => [['price_cents' => 100]]]);
        $beker = (int) $this->db->query("SELECT v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE p.name = 'Beker'")->fetchColumn();
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $drinks, 'name' => 'Pils', 'variants' => [['price_cents' => 250, 'deposit_variant_id' => $beker]]]);
        $o->json('POST', '/api/v1/catalog/products', ['category_id' => $fees, 'name' => 'Steunkaart', 'variants' => [['price_cents' => 1000]]]);
        self::assertSame(201, $o->status(), $o->last->content());
        foreach ($this->db->query('SELECT p.name, v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$this->o['org']])->fetchAll() as $r) {
            $this->ids[strtolower($r['name'])] = (int) $r['id'];
        }
        $this->ids['manager'] = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Penningmeester', 'pm@example.test', '593712', true);
        $this->ids['waiter'] = $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Tom', 'tom@example.test', '4826', true);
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
        self::assertSame(201, $d->status(), $d->last->content());

        return $d;
    }

    /** @param array<string, int> $items */
    private function sell(TestClient $d, array $items): void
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
        $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $sel, 'payments' => [['method' => 'cash']]]);
        self::assertSame(201, $d->status(), $d->last->content());
    }

    public function testAnnualReportWithFiscalYearHeadingsEventsDepositsAndExports(): void
    {
        $this->setUpClub();
        $o = $this->owner;

        // Boekjaar van juli tot juni; Bijdragen = Schenkingen, kasboek "Subsidie" = Subsidies.
        $o->json('POST', $this->q('/api/v1/club/cash-categories'), ['name' => 'Vergoedingen', 'direction' => 'out']);
        $o->json('POST', $this->q('/api/v1/club/cash-categories'), ['name' => 'Subsidie gemeente', 'direction' => 'in']);
        self::assertSame(201, $o->status(), $o->last->content());
        $settings = $o->json('GET', '/api/v1/annual-report/settings')['data'];
        self::assertSame(1, $settings['fiscal_year_start_month']);
        self::assertTrue($settings['can_edit_year']);
        $cashCats = array_column($settings['cash_categories'], null, 'name');
        self::assertNotEmpty($cashCats, 'Standaard kasboekcategorieën');
        $outCat = array_values(array_filter($settings['cash_categories'], static fn (array $c): bool => $c['direction'] !== 'in'))[0];
        $inCat = array_values(array_filter($settings['cash_categories'], static fn (array $c): bool => $c['direction'] !== 'out'))[0];
        $o->json('PUT', '/api/v1/annual-report/settings', ['fiscal_year_start_month' => 7,
            'categories' => [['id' => $this->ids['cat_fees'], 'heading' => 'donations']],
            'cash_categories' => [['id' => $inCat['id'], 'heading' => 'subsidies'], ['id' => $outCat['id'], 'heading' => 'salaries']]]);
        self::assertSame(200, $o->status(), $o->last->content());
        // Een uitgavenrubriek bij een verkoopcategorie kan niet.
        $o->json('PUT', '/api/v1/annual-report/settings', ['categories' => [['id' => $this->ids['cat_fees'], 'heading' => 'goods']]]);
        self::assertSame(422, $o->status());

        $d = $this->device();
        $event = $o->json('POST', $this->q('/api/v1/events'), ['name' => 'Zomerfeest', 'starts_on' => '2026-11-11', 'ends_on' => '2026-11-11'])['data']['id'];
        $o->json('POST', $this->q("/api/v1/events/$event/activate"), ['active' => true]);
        $o->json('POST', $this->q("/api/v1/events/$event/costs"), ['amount_cents' => 4000, 'description' => 'Huur tent']);
        self::assertSame(201, $o->status(), $o->last->content());
        $this->sell($d, ['pils' => 4, 'beker' => 4]); // 10,00 omzet + 4,00 waarborg (de kassa zet de beker erbij)
        $this->sell($d, ['steunkaart' => 2]);      // 20,00 schenking
        $d->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_in', 'amount_cents' => 5000, 'reason' => 'Gemeente', 'category_id' => $inCat['id']]);
        self::assertSame(200, $d->status(), $d->last->content());
        $d->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_out', 'amount_cents' => 1500, 'reason' => 'Vrijwilliger', 'category_id' => $outCat['id']]);
        $d->json('POST', '/api/v1/pos/cash/movements', ['type' => 'paid_out', 'amount_cents' => 700, 'reason' => 'Zonder categorie']);
        $o->json('POST', '/api/v1/deposits/write-off', ['location_id' => $this->o['location'], 'lines' => [['variant_id' => $this->ids['beker'], 'quantity' => 1]], 'reason' => 'Na het feest']);
        self::assertSame(201, $o->status(), $o->last->content());

        $r = $o->json('GET', '/api/v1/annual-report?year=2026')['data'];
        self::assertSame(200, $o->status(), $o->last->content());
        self::assertSame(['2026-07-01', '2027-06-30', '2026-2027'], [$r['from'], $r['to'], $r['label']]);
        $heads = [];
        foreach (['income', 'expenses'] as $side) {
            foreach ($r['statement'][$side] as $h) {
                $heads[$h['heading']] = $h['total_cents'];
            }
        }
        self::assertSame(['membership' => 0, 'donations' => 2000, 'subsidies' => 5000, 'other_income' => 1100, 'goods' => 4700, 'salaries' => 1500, 'other_expenses' => 0], $heads,
            'Andere ontvangsten = pils 10,00 + afgeboekte beker 1,00; goederen = factuur tent 40,00 + kasboek zonder categorie 7,00');
        self::assertSame([8100, 6200, 1900], [$r['summary']['income_cents'], $r['summary']['expenses_cents'], $r['summary']['result_cents']]);
        self::assertSame(3000, $r['summary']['sales_cents'], 'Waarborgen zijn geen omzet');
        self::assertSame(0, $r['previous']['income_cents']);
        self::assertSame('2025-2026', $r['previous']['label']);
        self::assertCount(12, $r['months']);
        self::assertSame(['2026-11', 3000, 400], [$r['months'][4]['month'], $r['months'][4]['sales_cents'], $r['months'][4]['deposit_cents']]);
        self::assertSame('Zomerfeest', $r['events'][0]['name']);
        self::assertSame(4000, $r['events'][0]['invoice_costs_cents']);
        self::assertSame(['cash'], array_column($r['payments'], 'method'));
        self::assertSame(3400, $r['payments'][0]['amount_cents']);
        self::assertSame(300, $r['open_at_end']['deposits_outstanding_cents'], '4 uitgegeven, 1 afgeboekt');

        // Het vorige boekjaar bevat niets van november 2026; een kalenderjaar wel.
        $prev = $o->json('GET', '/api/v1/annual-report?year=2025')['data'];
        self::assertSame(0, $prev['summary']['sales_cents']);

        // Export: CSV en Excel.
        $o->json('GET', '/api/v1/annual-report?year=2026&format=csv');
        self::assertSame(200, $o->status());
        $csv = $o->last->content();
        self::assertStringContainsString('## Minimumschema', $csv);
        self::assertStringContainsString('Subsidies;Kasboek: ' . $inCat['name'] . ';50,00', $csv);
        $o->json('GET', '/api/v1/annual-report?year=2026&format=xlsx');
        self::assertSame(200, $o->status());
        $file = tempnam(sys_get_temp_dir(), 'xlsxtest');
        file_put_contents($file, $o->last->content());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file) === true, 'Geldig zip-bestand');
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        self::assertStringContainsString('name="Minimumschema"', $workbook);
        self::assertStringContainsString('<v>50.00</v>', (string) $zip->getFromName('xl/worksheets/sheet2.xml'));
        self::assertNotFalse(simplexml_load_string((string) $zip->getFromName('xl/worksheets/sheet2.xml')), 'Geldige XML');
        $zip->close();
        unlink($file);
        self::assertContains('report.annual.export', $this->auditActions($this->o['org']));
    }

    public function testPermissionsAndTenantIsolation(): void
    {
        $this->setUpClub();
        // Een kelner (zonder rapporten) ziet het jaaroverzicht niet.
        $tom = $this->login('tom@example.test');
        $tom->json('GET', '/api/v1/annual-report?year=2026');
        self::assertContains($tom->status(), [401, 403], 'Geen back-office of geen rapporten');
        // Een manager mag rubrieken kiezen, maar het boekjaar niet wijzigen.
        $pm = $this->login('pm@example.test');
        $s = $pm->json('GET', '/api/v1/annual-report/settings')['data'];
        self::assertFalse($s['can_edit_year']);
        $pm->json('PUT', '/api/v1/annual-report/settings', ['fiscal_year_start_month' => 4]);
        self::assertSame(422, $pm->status());
        $pm->json('PUT', '/api/v1/annual-report/settings', ['categories' => [['id' => $this->ids['cat_fees'], 'heading' => 'subsidies']]]);
        self::assertSame(200, $pm->status(), $pm->last->content());
        // Ongeldig jaar.
        $pm->json('GET', '/api/v1/annual-report?year=1999');
        self::assertSame(422, $pm->status());

        // Een andere zaak kan de categorie van deze zaak niet wijzigen.
        $b = $this->bootstrapOrganization('Café Ander', 'ander@example.test');
        $other = $this->login('ander@example.test');
        $other->json('PUT', '/api/v1/annual-report/settings', ['categories' => [['id' => $this->ids['cat_fees'], 'heading' => 'membership']]]);
        self::assertSame(200, $other->status());
        self::assertSame('subsidies', $this->db->query('SELECT annual_heading FROM POS_categories WHERE id = ?', [$this->ids['cat_fees']])->fetchColumn());
        $r = $other->json('GET', '/api/v1/annual-report?year=2026')['data'];
        self::assertSame([['id' => $b['location'], 'name' => $r['locations'][0]['name']]], $r['locations']);
        self::assertSame(0, $r['summary']['income_cents']);
    }
}
