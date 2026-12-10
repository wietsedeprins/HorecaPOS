<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Database\SqlSplitter;
use App\Core\Uuid;
use App\Modules\Organization\TrialResetSql;
use App\Modules\Printing\Layouts;
use Tests\Support\TestClient;

/**
 * Live-sprint: btw-regime "niet btw-plichtig" (L1–L3), startcontrole (L5) en nulstelling na het
 * proefdraaien (L6).
 */
final class LiveSprintTest extends ApiTestCase
{
    /** @var array<string, int> */
    private array $ids = [];
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    /** Vereniging: Dranken (Pils € 2,00; Cola € 2,00 in subcategorie Frisdrank), Eten (Croque € 6,00). */
    private function setUpClub(bool $exempt = true): void
    {
        $this->o = $this->bootstrapOrganization('VC De Hoek');
        $this->owner = $this->login('eigenaar@example.test');
        if ($exempt) {
            $this->owner->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt', 'receipt_name' => 'Supportersclub De Hoek vzw']);
            self::assertSame(200, $this->owner->status());
        }
        $org = $this->o['org'];
        $areas = $this->db->query('SELECT name, id FROM POS_production_areas WHERE organization_id = ?', [$org])->fetchAll(\PDO::FETCH_KEY_PAIR);
        $drinks = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $soft = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Frisdrank', 'parent_id' => $drinks])['data']['id'];
        $food = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Eten'])['data']['id'];
        // Er wordt btw A meegestuurd: bij niet btw-plichtig negeert de server dat (D).
        foreach ([['Pils', $drinks, 'Bar', 200], ['Cola', $soft, 'Bar', 200], ['Croque', $food, 'Keuken', 600]] as [$name, $cat, $area, $price]) {
            $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => (int) $areas[$area], 'name' => $name,
                'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => $price]]]);
            self::assertSame(201, $this->owner->status(), $name);
        }
        foreach ($this->db->query('SELECT p.name, v.id, p.id AS pid FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE v.organization_id = ?', [$org])->fetchAll() as $r) {
            $this->ids[strtolower($r['name'])] = (int) $r['id'];
            $this->ids['product:' . $r['name']] = (int) $r['pid'];
        }
        $zaal = (int) $this->db->query('SELECT id FROM POS_floor_areas WHERE location_id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', '/api/v1/floor/tables/bulk', ['floor_area_id' => $zaal, 'from' => 1, 'to' => 3]);
        foreach ($this->db->query('SELECT name, id FROM POS_tables WHERE location_id = ?', [$this->o['location']])->fetchAll(\PDO::FETCH_KEY_PAIR) as $n => $id) {
            $this->ids['t' . $n] = (int) $id;
        }
        $this->ids['waiter'] = $this->createUser($org, $this->o['location'], 'waiter', 'Vrijwilliger', null, '4826');
        $this->ids['manager'] = $this->createUser($org, $this->o['location'], 'manager', 'Penningmeester', 'pm@example.test', '593712', true);
    }

    private function device(): TestClient
    {
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client('192.0.2.81');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);

        return $d;
    }

    private function as(TestClient $d, string $who): void
    {
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $this->ids[$who], 'pin' => ['waiter' => '4826', 'manager' => '593712'][$who]]);
        self::assertSame(200, $d->status(), "Aanmelden als $who");
    }

    /** @param array<string, int> $items @return array<string, mixed> ticket */
    private function sell(TestClient $d, string $table, array $items, array $payments): array
    {
        $lines = [];
        foreach ($items as $v => $q) {
            $lines[] = ['variant_id' => $this->ids[$v], 'quantity' => $q];
        }
        $o = $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'table', 'table_id' => $this->ids[$table]], 'lines' => $lines])['data'];
        self::assertSame(201, $d->status());
        $pay = [];
        foreach ($o['sends'] as $s) {
            foreach ($s['lines'] as $l) {
                $pay[] = ['order_line_id' => $l['id'], 'quantity' => $l['quantity']];
            }
        }
        $t = $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => $pay, 'payments' => $payments])['data'];
        self::assertSame(201, $d->status(), (string) json_encode($t));

        return $t;
    }

    // ---------------------------------------------------------------- L1–L3: btw-regime

    public function testSettingsOnlyForTheOwnerAuditedAndExemptForcesZeroVat(): void
    {
        $this->setUpClub(false);
        $o = $this->owner;
        self::assertSame(['name' => 'VC De Hoek', 'vat_regime' => 'liable', 'receipt_name' => null, 'ticket_name' => 'VC De Hoek'],
            $o->json('GET', '/api/v1/organization/settings')['data'], 'De testopzet is btw-plichtig');
        self::assertSame(['A', 'A'], $this->db->query("SELECT tax_label_eat_in, tax_label_take_away FROM POS_products WHERE name = 'Pils'")->fetch(\PDO::FETCH_NUM));

        // Ongeldige invoer, en de penningmeester (manager) mag het niet wijzigen.
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'misschien']);
        self::assertSame(422, $o->status());
        $pm = $this->login('pm@example.test');
        $pm->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt']);
        self::assertSame(403, $pm->status());
        $pm->json('GET', '/api/v1/organization/settings');
        self::assertSame(200, $pm->status(), 'Lezen mag wel');

        $version = (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$this->o['org']])->fetchColumn();
        $s = $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'exempt', 'receipt_name' => '  Supportersclub De Hoek vzw '])['data'];
        self::assertSame(['name' => 'VC De Hoek', 'vat_regime' => 'exempt', 'receipt_name' => 'Supportersclub De Hoek vzw', 'ticket_name' => 'Supportersclub De Hoek vzw'], $s);
        self::assertSame([['D', 'D']], array_values(array_unique($this->db->query('SELECT tax_label_eat_in, tax_label_take_away FROM POS_products WHERE organization_id = ?', [$this->o['org']])->fetchAll(\PDO::FETCH_NUM), SORT_REGULAR)));
        self::assertSame($version + 1, (int) $this->db->query('SELECT catalog_version FROM POS_organizations WHERE id = ?', [$this->o['org']])->fetchColumn());
        self::assertContains('organization.settings_changed', $this->auditActions($this->o['org']));

        // Catalogus: btw-label wordt genegeerd; CSV zonder btw-kolommen werkt.
        $cat = (int) $this->db->query("SELECT id FROM POS_categories WHERE name = 'Eten'")->fetchColumn();
        $id = $o->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'name' => 'Hotdog', 'tax_label_eat_in' => 'B', 'variants' => [['price_cents' => 300]]])['data']['id'];
        self::assertSame(['D', 'D'], $this->db->query('SELECT tax_label_eat_in, tax_label_take_away FROM POS_products WHERE id = ?', [$id])->fetch(\PDO::FETCH_NUM));
        self::assertTrue($o->json('GET', '/api/v1/catalog/admin')['data']['vat_exempt']);
        $r = $o->json('POST', '/api/v1/catalog/import', ['csv' => "categorie;product;prijs\nDranken;Water;1,50\nEten;Chips;1,00\n", 'dry_run' => false])['data'];
        self::assertTrue($r['imported'], (string) json_encode($r));
        self::assertSame(['D', 'D'], $this->db->query("SELECT tax_label_eat_in, tax_label_take_away FROM POS_products WHERE name = 'Water'")->fetch(\PDO::FETCH_NUM));

        // Terug naar btw-plichtig: de btw-kolommen zijn weer verplicht.
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'liable', 'receipt_name' => '']);
        self::assertNull($o->json('GET', '/api/v1/organization/settings')['data']['receipt_name']);
        $r = $o->json('POST', '/api/v1/catalog/import', ['csv' => "categorie;product;prijs\nDranken;Sap;2,50\n", 'dry_run' => true])['data'];
        self::assertFalse($r['valid']);
    }

    public function testExemptTicketsReportsAndExportsShowNoVatAndOldTicketsKeepTheirRegime(): void
    {
        $this->setUpClub();
        $d = $this->device();
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $this->as($d, 'waiter');
        $t1 = $this->sell($d, 't1', ['pils' => 2, 'cola' => 1, 'croque' => 1], [['method' => 'cash', 'tendered_cents' => 2000]]);

        // Ticket: geen btw, eigen naam, betalingsbewijs.
        self::assertTrue($t1['vat_exempt']);
        self::assertSame([], $t1['vat']);
        self::assertSame('TICKET', $t1['title']);
        self::assertSame('Betalingsbewijs — Supportersclub De Hoek vzw is niet btw-plichtig', $t1['disclaimer']);
        self::assertSame('Supportersclub De Hoek vzw', $t1['header']['name']);
        self::assertNull($t1['header']['vat_number']);
        self::assertSame([''], array_values(array_unique(array_column($t1['lines'], 'tax_label'))));
        self::assertSame('exempt', $this->db->query('SELECT vat_regime FROM POS_tickets WHERE id = ?', [$t1['id']])->fetchColumn());
        $bon = (new Layouts(32, true))->receipt($t1, 1, false);
        self::assertStringContainsString('Betalingsbewijs', $bon);
        self::assertStringNotContainsString('Btw', $bon);
        self::assertStringNotContainsString('KASTICKET', $bon);

        // Z-rapport: geen btw (momentopname in het rapport).
        $this->as($d, 'manager');
        $expected = $d->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'];
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => $expected, 'counts' => []]);
        $z = $d->json('POST', '/api/v1/pos/reports/z')['data'];
        self::assertSame(201, $d->status());
        self::assertTrue($z['vat_exempt']);
        $o = $this->owner = $this->login('eigenaar@example.test');
        $o->json('GET', '/api/v1/reports/z/' . $z['id'] . '/csv?location_id=' . $this->o['location']);
        self::assertStringNotContainsString('Btw-label', $o->last->content());
        self::assertStringNotContainsString('Btw', (new Layouts(32, true))->report($z, 2));

        // Dagboek per (hoofd)categorie: Cola valt onder Dranken; de som is de netto omzet.
        $day = $z['business_date'];
        $book = $o->json('GET', '/api/v1/accounting/daybook?location_id=' . $this->o['location'] . "&from=$day&to=$day")['data'];
        self::assertTrue($book['vat_exempt']);
        self::assertSame(['Dranken', 'Eten'], $book['categories']);
        self::assertSame(['Dranken' => 600, 'Eten' => 600], $book['days'][0]['categories']);
        self::assertSame(1200, $book['days'][0]['net_cents']);
        $o->json('GET', '/api/v1/accounting/daybook?location_id=' . $this->o['location'] . "&from=$day&to=$day&format=csv");
        $csv = $o->last->content();
        self::assertStringStartsWith("\xEF\xBB\xBFBedrijfsdag;Z-nummer;Tickets;Omzet Dranken;Omzet Eten;Verkoop;Terugbetaald;Netto omzet;Ontvangen Cash", $csv);
        self::assertStringContainsString(';6,00;6,00;12,00;0,00;12,00;12,00;', $csv);
        $o->json('GET', '/api/v1/accounting/detail?location_id=' . $this->o['location'] . "&from=$day&to=$day");
        self::assertStringStartsWith("\xEF\xBB\xBFBedrijfsdag;Tijd;Type;Ticket;Medewerker;Product;Variant;Extra's;Aantal;Bruto;Korting;Totaal;Betaalwijzen\r\n", $o->last->content());

        // Archief vermeldt "niet btw-plichtig".
        $o->json('GET', '/api/v1/archive/download?location_id=' . $this->o['location'] . '&period=' . substr($day, 0, 7));
        self::assertSame(200, $o->status());
        self::assertStringContainsString('niet btw-plichtig', $o->last->content());

        // Overschakelen naar btw-plichtig: het oude ticket blijft een betalingsbewijs, een nieuw ticket toont btw.
        $o->json('PUT', '/api/v1/organization/settings', ['vat_regime' => 'liable', 'receipt_name' => 'Supportersclub De Hoek vzw']);
        $old = $o->json('GET', '/api/v1/tickets/' . $t1['id'] . '?location_id=' . $this->o['location'])['data'];
        self::assertTrue($old['vat_exempt']);
        self::assertSame([], $old['vat']);
        $this->clock->advance(86400);
        $d->forgetCsrf();
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $t2 = $this->sell($d, 't2', ['pils' => 1], [['method' => 'card', 'amount_cents' => 200]]);
        self::assertFalse($t2['vat_exempt']);
        self::assertSame('KASTICKET', $t2['title']);
        self::assertCount(1, $t2['vat'], 'Btw-plichtig: btw-overzicht (hier D 0 %, de producten staan nog op D)');
    }

    // ---------------------------------------------------------------- L5: startcontrole

    public function testStartCheckListsWhatIsMissingWithoutSecrets(): void
    {
        $this->setUpClub();
        $o = $this->owner;
        $r = $o->json('GET', '/api/v1/start?location_id=' . $this->o['location'])['data'];
        self::assertTrue($r['can_edit_settings']);
        $items = array_column($r['items'], null, 'key');
        self::assertSame(['mfa', 'vat', 'catalog', 'floor', 'devices', 'staff', 'printers', 'terminal', 'stock', 'archive', 'https', 'security', 'data'], array_keys($items));
        self::assertSame('ok', $items['vat']['status']);
        self::assertStringContainsString('Supportersclub De Hoek vzw', $items['vat']['detail']);
        self::assertSame('ok', $items['catalog']['status']);
        self::assertSame('ok', $items['floor']['status']);
        self::assertSame('fail', $items['devices']['status'], 'Nog geen kassatoestel');
        self::assertSame('warn', $items['staff']['status'], 'De eigenaar mag de kassa gebruiken, maar heeft geen PIN');
        self::assertStringContainsString('2 van 3 met PIN', $items['staff']['detail']);
        self::assertSame('warn', $items['printers']['status']);
        self::assertSame('warn', $items['stock']['status']);
        self::assertSame('ok', $items['https']['status'], 'De testclient gebruikt https');
        self::assertStringContainsString('Nog geen tickets', $items['data']['detail']);

        $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Zonder PIN');
        $d = $this->device();
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $this->sell($d, 't1', ['pils' => 1], [['method' => 'cash', 'tendered_cents' => 200]]);
        $o->json('POST', '/api/v1/stock/products/' . $this->ids['product:Pils'] . '/count?location_id=' . $this->o['location'], ['counted' => '10']);
        $items = array_column($o->json('GET', '/api/v1/start?location_id=' . $this->o['location'])['data']['items'], null, 'key');
        self::assertSame('ok', $items['devices']['status']);
        self::assertSame('warn', $items['staff']['status']);
        self::assertStringContainsString('Zonder PIN', $items['staff']['detail']);
        self::assertStringContainsString('2 product(en) nog niet geteld', $items['stock']['detail']);
        self::assertStringContainsString('1 ticket(s)', $items['data']['detail']);

        // Geen geheimen, paden of serverinstellingen in de uitvoer.
        $raw = json_encode($o->json('GET', '/api/v1/start?location_id=' . $this->o['location']), JSON_UNESCAPED_UNICODE);
        foreach (['password', 'hash', 'secret', 'api_key', 'token', dirname(__DIR__, 2), 'DB_', 'APP_KEY'] as $needle) {
            self::assertStringNotContainsStringIgnoringCase($needle, (string) $raw, $needle);
        }

        // De penningmeester (reports.view) mag kijken, maar niet wijzigen; een vrijwilliger in beheer niet.
        $pm = $this->login('pm@example.test');
        self::assertFalse($pm->json('GET', '/api/v1/start?location_id=' . $this->o['location'])['data']['can_edit_settings']);
        $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Kelner', 'k@example.test', null, true);
        $k = $this->login('k@example.test');
        $k->json('GET', '/api/v1/start?location_id=' . $this->o['location']);
        self::assertContains($k->status(), [401, 403]);
    }

    // ---------------------------------------------------------------- L6: nulstelling

    public function testTrialResetRefusesUnsafeRunsAndWipesOnlyTransactionData(): void
    {
        $this->setUpClub();
        $d = $this->device();
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $t = $this->sell($d, 't1', ['pils' => 2, 'croque' => 1], [['method' => 'cash', 'tendered_cents' => 2000]]);
        $r = $d->json('POST', '/api/v1/pos/tickets/' . $t['id'] . '/refund', ['ticket_uuid' => Uuid::v7(), 'method' => 'cash', 'reason' => 'Proef',
            'lines' => [['ticket_line_id' => $t['lines'][0]['id'], 'quantity' => 1]]]);
        self::assertSame(201, $d->status(), (string) json_encode($r));
        $this->sell($d, 't2', ['cola' => 1], [['method' => 'card', 'amount_cents' => 200]]);
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => $d->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'], 'counts' => []]);
        $d->json('POST', '/api/v1/pos/reports/z');
        self::assertSame(201, $d->status());
        $day = (string) $this->db->query('SELECT MAX(business_date) FROM POS_tickets')->fetchColumn();
        $this->owner->json('POST', '/api/v1/stock/products/' . $this->ids['product:Pils'] . '/delivery?location_id=' . $this->o['location'], ['quantity' => '24']);

        $counts = fn (): array => array_combine(TrialResetSql::tables(), array_map(
            fn (string $t): int => (int) $this->db->query("SELECT COUNT(*) FROM $t")->fetchColumn(), TrialResetSql::tables()));
        $before = $counts();
        foreach (['POS_tickets', 'POS_ticket_lines', 'POS_orders', 'POS_order_lines', 'POS_z_reports', 'POS_fiscal_journal', 'POS_cash_sessions', 'POS_stock_movements', 'POS_journal_heads', 'POS_ticket_counters'] as $table) {
            self::assertGreaterThan(0, $before[$table], $table);
        }

        // 1. Datum niet ingevuld → weigert, niets gewijzigd.
        self::assertRefused(TrialResetSql::build(), 'STOP_vul_bovenaan_een_geldige_laatste_proefdag_in');
        // 2. Datum in de toekomst → weigert.
        self::assertRefused(TrialResetSql::build('2999-01-01'), 'STOP_vul_bovenaan_een_geldige_laatste_proefdag_in');
        // 3. Er zijn tickets na de opgegeven dag (echte gegevens) → weigert.
        $before2 = (new \DateTimeImmutable($day))->modify('-1 day')->format('Y-m-d');
        self::assertRefused(TrialResetSql::build($before2), 'STOP_er_zijn_al_tickets_of_Z_rapporten_na_de_laatste_proefdag');
        self::assertSame($before, $counts(), 'Na een weigering is er niets gewist');

        // 4. Goed ingevuld → alle transactietabellen leeg, instellingen behouden.
        $settings = fn (): array => [
            $this->db->query('SELECT COUNT(*) FROM POS_products')->fetchColumn(), $this->db->query('SELECT COUNT(*) FROM POS_users')->fetchColumn(),
            $this->db->query('SELECT COUNT(*) FROM POS_tables')->fetchColumn(), $this->db->query('SELECT COUNT(*) FROM POS_devices')->fetchColumn(),
            $this->db->query('SELECT COUNT(*) FROM POS_role_permissions')->fetchColumn(), $this->db->query('SELECT COUNT(*) FROM POS_stock_items')->fetchColumn(),
            $this->db->query('SELECT vat_regime, receipt_name FROM POS_organizations')->fetch(\PDO::FETCH_NUM),
        ];
        $kept = $settings();
        $audit = (int) $this->db->query('SELECT COUNT(*) FROM POS_audit_log')->fetchColumn();
        $this->runScript(TrialResetSql::build($day));
        self::assertSame(array_fill_keys(TrialResetSql::tables(), 0), $counts());
        self::assertSame($kept, $settings());
        self::assertSame([0, null], array_map(static fn ($v) => $v === null ? null : (int) $v, $this->db->query("SELECT on_hand_milli, last_counted_at FROM POS_stock_items WHERE product_id = {$this->ids['product:Pils']}")->fetch(\PDO::FETCH_NUM)));
        self::assertSame($audit + 1, (int) $this->db->query('SELECT COUNT(*) FROM POS_audit_log')->fetchColumn(), 'Audit-log behouden + nulstelling');
        self::assertSame(['trial.reset', $day], array_values($this->db->query("SELECT action, JSON_UNQUOTE(JSON_EXTRACT(details, '$.laatste_proefdag')) FROM POS_audit_log ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_NUM)));

        // 5. De kassa werkt meteen: nieuwe dag, ticket 1, Z 1, journaal in orde.
        $this->clock->advance(86400);
        $d->forgetCsrf();
        $this->as($d, 'manager');
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        self::assertSame(201, $d->status());
        $n = $this->sell($d, 't1', ['pils' => 1], [['method' => 'cash', 'tendered_cents' => 200]]);
        self::assertSame(1, $n['number']);
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => $d->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'], 'counts' => []]);
        $z = $d->json('POST', '/api/v1/pos/reports/z')['data'];
        self::assertSame(1, $z['number']);
        $o = $this->login('eigenaar@example.test');
        $v = $o->json('POST', '/api/v1/journal/verify', ['location_id' => $this->o['location']])['data'];
        self::assertSame('intact', $v['status'], (string) json_encode($v));
        self::assertSame(-1000, (int) $this->db->query("SELECT on_hand_milli FROM POS_stock_items WHERE product_id = {$this->ids['product:Pils']}")->fetchColumn());
    }

    private function assertRefused(string $sql, string $constraint): void
    {
        try {
            $this->runScript($sql);
            self::fail('Het script had moeten weigeren');
        } catch (\PDOException $e) {
            self::assertStringContainsString($constraint, $e->getMessage());
        }
        // phpMyAdmin stopt bij de fout; de verbinding (en dus de tijdelijke tabellen) verdwijnt daarna.
        $this->db->pdo()->exec('DROP TEMPORARY TABLE IF EXISTS pos_nulstelling_datum, pos_nulstelling_echt, pos_nulstelling_versie');
    }

    private function runScript(string $sql): void
    {
        foreach (SqlSplitter::split($sql) as $statement) {
            $st = $this->db->pdo()->query($statement); // ook de SELECT op het einde, zoals phpMyAdmin
            $st->fetchAll();
            $st->closeCursor();
        }
    }
}
