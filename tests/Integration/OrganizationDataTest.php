<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use App\Modules\Organization\OrganizationData;
use Tests\Support\TestClient;

/**
 * Sprint 10 (N10): volledige export per organisatie (zonder geheimen) en nulstelling door de
 * eigenaar, zonder dat een andere organisatie geraakt wordt.
 */
final class OrganizationDataTest extends ApiTestCase
{
    /** @return array{o: array{org: int, location: int, owner: int}, owner: TestClient, ticket: int} */
    private function clubWithSale(string $name, string $email, string $ip, bool $exempt = true): array
    {
        $o = $this->bootstrapOrganization($name, $email);
        if ($exempt) {
            $this->db->query("UPDATE POS_organizations SET vat_regime = 'exempt' WHERE id = ?", [$o['org']]);
        }
        $owner = $this->login($email, self::PASSWORD, $ip);
        $bar = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Bar'", [$o['org']])->fetchColumn();
        $cat = $owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken ' . $name])['data']['id'];
        $owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $bar, 'name' => 'Pils ' . $name,
            'tax_label_eat_in' => 'D', 'tax_label_take_away' => 'D', 'variants' => [['price_cents' => 200]]]);
        self::assertSame(201, $owner->status(), $owner->last->content());
        $variant = (int) $this->db->query('SELECT id FROM POS_product_variants WHERE organization_id = ?', [$o['org']])->fetchColumn();
        $staff = $this->createUser($o['org'], $o['location'], 'manager', 'Kassa ' . $name, null, '593712');
        $code = $owner->json('POST', '/api/v1/devices', ['location_id' => $o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $d = $this->client($ip);
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $staff, 'pin' => '593712']);
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $order = $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'],
            'lines' => [['variant_id' => $variant, 'quantity' => 2]]])['data'];
        self::assertSame(201, $d->status(), $d->last->content());
        $t = $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => [['order_line_id' => $order['sends'][0]['lines'][0]['id'], 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'tendered_cents' => 400]]])['data'];
        self::assertSame(201, $d->status(), $d->last->content());

        return ['o' => $o, 'owner' => $owner, 'ticket' => (int) $t['id']];
    }

    private function rows(string $table, int $org): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM $table WHERE organization_id = ?", [$org])->fetchColumn();
    }

    public function testEveryTableWithAnOrganizationIsCovered(): void
    {
        $tables = $this->db->query("SELECT table_name FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'organization_id' ORDER BY table_name")->fetchAll(\PDO::FETCH_COLUMN);
        $listed = OrganizationData::TABLES;
        sort($listed);
        sort($tables);
        self::assertSame($tables, $listed, 'Nieuwe tabel met organization_id? Voeg ze toe aan OrganizationData::TABLES (export, verwijderen).');
    }

    public function testExportContainsOwnDataOnlyAndNoSecrets(): void
    {
        $a = $this->clubWithSale('VC Alfa', 'alfa@example.test', '198.51.100.31');
        $b = $this->clubWithSale('VC Beta', 'beta@example.test', '198.51.100.32');

        $a['owner']->json('GET', '/api/v1/organization/export');
        self::assertSame(200, $a['owner']->status());
        $zip = $a['owner']->last->content();
        self::assertStringStartsWith("PK\x03\x04", $zip);
        foreach (['LEESMIJ.txt', 'gegevens/POS_tickets.jsonl', 'gegevens/POS_users.jsonl', 'gegevens/POS_audit_log.jsonl', 'Pils VC Alfa', 'alfa@example.test'] as $needle) {
            self::assertStringContainsString($needle, $zip, $needle);
        }
        // Niets van de andere vereniging, geen geheimen.
        foreach (['VC Beta', 'beta@example.test', 'password_hash', 'pin_hash', 'token_hash', 'POS_user_mfa', 'POS_user_recovery_codes', '$argon2', '$2y$'] as $needle) {
            self::assertStringNotContainsString($needle, $zip, $needle);
        }
        self::assertNotNull($this->db->query('SELECT exported_at FROM POS_subscriptions WHERE organization_id = ?', [$a['o']['org']])->fetchColumn());
        self::assertContains('organization.exported', $this->auditActions($a['o']['org']));

        // Alleen de eigenaar.
        $this->createUser($a['o']['org'], $a['o']['location'], 'manager', 'Mia', 'mia@example.test', '1357', true);
        $mia = $this->login('mia@example.test', self::PASSWORD, '198.51.100.33');
        $mia->json('GET', '/api/v1/organization/export');
        self::assertSame(403, $mia->status());
        self::assertGreaterThan(0, $b['ticket']);
    }

    public function testResetNeedsExportNameAndPasswordAndOnlyTouchesOwnOrganization(): void
    {
        $a = $this->clubWithSale('VC Alfa', 'alfa@example.test', '198.51.100.31');
        $b = $this->clubWithSale('VC Beta', 'beta@example.test', '198.51.100.32');
        $owner = $a['owner'];
        $org = $a['o']['org'];

        $owner->json('POST', '/api/v1/organization/reset', ['confirm' => 'VC Alfa', 'password' => self::PASSWORD]);
        self::assertSame(['export_required', 409], [json_decode($owner->last->content(), true)['error']['code'], $owner->status()]);
        $owner->json('GET', '/api/v1/organization/export');
        $owner->json('POST', '/api/v1/organization/reset', ['confirm' => 'VC Alpha', 'password' => self::PASSWORD]);
        self::assertSame('confirm_required', json_decode($owner->last->content(), true)['error']['code']);
        $owner->json('POST', '/api/v1/organization/reset', ['confirm' => 'VC Alfa', 'password' => 'fout-wachtwoord']);
        self::assertSame(401, $owner->status());
        self::assertSame(1, $this->rows('POS_tickets', $org), 'Nog niets gewist');

        // Export ouder dan 24 uur telt niet.
        $this->clock->advance(OrganizationData::EXPORT_VALID_SECONDS + 60);
        $owner = $this->login('alfa@example.test', self::PASSWORD, '198.51.100.31');
        $owner->json('POST', '/api/v1/organization/reset', ['confirm' => 'VC Alfa', 'password' => self::PASSWORD]);
        self::assertSame(409, $owner->status());
        $owner->json('GET', '/api/v1/organization/export');
        $owner->json('POST', '/api/v1/organization/reset', ['confirm' => 'VC Alfa', 'password' => self::PASSWORD]);
        self::assertSame(200, $owner->status(), $owner->last->content());

        foreach (['POS_tickets', 'POS_ticket_lines', 'POS_ticket_payments', 'POS_orders', 'POS_order_lines', 'POS_cash_sessions', 'POS_fiscal_journal'] as $t) {
            self::assertSame(0, $this->rows($t, $org), $t);
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_ticket_counters WHERE location_id = ?', [$a['o']['location']])->fetchColumn());
        foreach (['POS_products', 'POS_users', 'POS_devices'] as $t) {
            self::assertGreaterThan(0, $this->rows($t, $org), "$t blijft");
        }
        self::assertContains('organization.reset', $this->auditActions($org));
        // De andere vereniging is ongemoeid.
        self::assertSame(1, $this->rows('POS_tickets', $b['o']['org']));
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_ticket_counters WHERE location_id = ?', [$b['o']['location']])->fetchColumn());
    }

    public function testVatLiableOrganizationsCannotReset(): void
    {
        $a = $this->clubWithSale('Café Gamma', 'gamma@example.test', '198.51.100.34', false);
        $a['owner']->json('GET', '/api/v1/organization/export');
        $a['owner']->json('POST', '/api/v1/organization/reset', ['confirm' => 'Café Gamma', 'password' => self::PASSWORD]);
        self::assertSame('retention_required', json_decode($a['owner']->last->content(), true)['error']['code']);
        self::assertSame(1, $this->rows('POS_tickets', $a['o']['org']));
    }
}
