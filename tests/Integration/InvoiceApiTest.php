<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Organization\OrganizationData;
use Tests\Support\TestClient;

/**
 * Sprint 11 (P3): facturen voor het abonnement: alleen met verkopersgegevens, één per betaling,
 * nummering zonder gaten per jaar, onveranderlijk (creditnota), momentopname, CSV per kwartaal.
 */
final class InvoiceApiTest extends ApiTestCase
{
    private const SELLER = [
        'invoicing.seller_name' => 'Omewiet', 'invoicing.seller_legal_form' => 'BV', 'invoicing.seller_address' => 'Kerkstraat 1',
        'invoicing.seller_postcode' => '9000', 'invoicing.seller_city' => 'Gent', 'invoicing.seller_company_number' => '0123.456.789',
        'invoicing.seller_iban' => 'BE00 0000 0000 0000',
    ];

    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    /** @param array<string, mixed> $config */
    private function paidClub(array $config = []): void
    {
        $this->appConfig = ['saas.mollie_api_key' => $this->mollie->apiKey, 'app.url' => 'https://app.example.test'] + $config;
        $this->o = $this->bootstrapOrganization('VC Factuur');
        $this->db->query("UPDATE POS_subscriptions SET complimentary = 0, trial_ends_at = '2026-11-26 12:00:00'");
        $this->owner = $this->login('eigenaar@example.test');
        $this->owner->json('POST', '/api/v1/billing/start');
        $this->mollie->pay($this->mollie->lastPaymentId());
        $this->owner->json('GET', '/api/v1/billing'); // terug van Mollie: status opvragen
    }

    /** @return list<array<string, mixed>> */
    private function invoices(): array
    {
        return $this->owner->json('GET', '/api/v1/billing/invoices')['data']['invoices'];
    }

    public function testNoInvoicesWithoutSellerDetails(): void
    {
        $this->paidClub();
        self::assertSame('active', $this->owner->json('GET', '/api/v1/billing')['data']['status']);
        $d = $this->owner->json('GET', '/api/v1/billing/invoices')['data'];
        self::assertSame([false, []], [$d['enabled'], $d['invoices']]);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_invoices')->fetchColumn());
        self::assertFalse($this->owner->json('GET', '/api/v1/billing')['data']['invoicing']);
    }

    public function testInvoicePerPaymentWithGaplessNumbersAndSnapshot(): void
    {
        $this->paidClub(self::SELLER);
        $list = $this->invoices();
        self::assertCount(1, $list);
        $i = $list[0];
        self::assertSame(['2026-0001', 'invoice', 2000, 2000, 0, 'exempt'], [$i['number'], $i['kind'], $i['total_cents'], $i['net_cents'], $i['vat_cents'], $i['vat_mode']]);
        self::assertSame(['Omewiet', '0123.456.789', 'Bijzondere vrijstellingsregeling kleine ondernemingen'], [$i['seller']['name'], $i['seller']['company_number'], $i['seller']['exempt_note']]);
        self::assertSame('VC Factuur', $i['customer']['name']);
        self::assertSame('Abonnement HorecaPOS, 1 maand (26/11/2026 – 25/12/2026)', $i['description']);
        $mail = end($this->mailer->sent);
        self::assertSame(['eigenaar@example.test', 'HorecaPOS: factuur 2026-0001'], [$mail['to'], $mail['subject']]);
        self::assertStringContainsString('https://app.example.test/factuur?id=' . $i['id'], $mail['body']);
        self::assertContains('billing.invoiced', $this->auditActions($this->o['org']));

        // De webhook van dezelfde betaling nog eens: geen tweede factuur.
        $hook = $this->client('203.0.113.20');
        $hook->json('POST', '/api/v1/webhooks/billing', ['id' => $this->mollie->lastPaymentId()], false);
        self::assertCount(1, $this->invoices());

        // Facturatiegegevens wijzigen: geldt voor volgende facturen, de bestaande blijft gelijk.
        $this->owner->json('PUT', '/api/v1/billing/details', ['billing_company_number' => '12345']);
        self::assertSame(422, $this->owner->status());
        $this->owner->json('PUT', '/api/v1/billing/details', ['billing_name' => 'Voetbalclub Factuur vzw', 'billing_address' => 'Sportlaan 3', 'billing_postcode' => '9000',
            'billing_city' => 'Gent', 'billing_company_number' => '0987.654.321']);
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertSame('VC Factuur', $this->owner->json('GET', '/api/v1/billing/invoices/' . $i['id'])['data']['invoice']['customer']['name'], 'Momentopname');

        // Volgende maand: factuur 0002 met de nieuwe gegevens.
        $this->clock->advance(46 * 86400);
        $rec = $this->mollie->recurring((string) array_key_first($this->mollie->subscriptions));
        $hook->json('POST', '/api/v1/webhooks/billing', ['id' => $rec], false);
        $this->owner = $this->login('eigenaar@example.test');
        $list = $this->invoices();
        self::assertSame(['2026-0002', 'Voetbalclub Factuur vzw', '0987654321'], [$list[0]['number'], $list[0]['customer']['name'], $list[0]['customer']['company_number']]);

        // Nieuw jaar: nummering start opnieuw.
        $this->clock->advance(31 * 86400);
        $rec = $this->mollie->recurring((string) array_key_first($this->mollie->subscriptions));
        $hook->json('POST', '/api/v1/webhooks/billing', ['id' => $rec], false);
        $this->owner = $this->login('eigenaar@example.test');
        self::assertSame('2027-0001', $this->invoices()[0]['number']);
        self::assertSame(['2026-0001', '2026-0002', '2027-0001'], $this->db->query('SELECT number FROM POS_invoices ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testVatLiableSplitsTheTotal(): void
    {
        $this->paidClub(self::SELLER + ['invoicing.vat_mode' => 'liable', 'invoicing.seller_vat_number' => 'BE0123456789']);
        $i = $this->invoices()[0];
        self::assertSame(['liable', 2100, 1653, 347, 2000, null], [$i['vat_mode'], $i['vat_rate_bp'], $i['net_cents'], $i['vat_cents'], $i['total_cents'], $i['seller']['exempt_note']]);
    }

    public function testOnlyOwnInvoicesAndOnlyTheOwner(): void
    {
        $this->paidClub(self::SELLER);
        $id = $this->invoices()[0]['id'];
        $this->bootstrapOrganization('VC Ander', 'ander@example.test');
        $other = $this->login('ander@example.test', self::PASSWORD, '198.51.100.71');
        $other->json('GET', '/api/v1/billing/invoices/' . $id);
        self::assertSame(404, $other->status());
        $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Mia', 'mia@example.test', '5937', true);
        $mia = $this->login('mia@example.test', self::PASSWORD, '198.51.100.72');
        $mia->json('GET', '/api/v1/billing/invoices/' . $id);
        self::assertSame(403, $mia->status());
    }

    public function testCreditNoteQuarterCsvAndInvoicesSurviveDeletion(): void
    {
        $this->paidClub(self::SELLER);
        $id = $this->invoices()[0]['id'];
        $this->db->query('INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES (?, ?, ?)', ['wiet@example.test', 'Wiet', (new \App\Services\Security\PasswordHasher())->hash('Platform-Wachtwoord-123')]);
        $p = $this->client('198.51.100.90');
        $p->json('POST', '/api/v1/platform/login', ['email' => 'wiet@example.test', 'password' => 'Platform-Wachtwoord-123']);
        $secret = \App\Services\Security\Base32::decode(str_replace(' ', '', $p->json('POST', '/api/v1/platform/mfa/enroll')['data']['secret']));
        $p->json('POST', '/api/v1/platform/mfa/verify', ['code' => \App\Services\Security\Totp::code((string) $secret, \App\Services\Security\Totp::step($this->clock->now()->getTimestamp()))]);
        self::assertSame(200, $p->status(), $p->last->content());

        $p->json('POST', "/api/v1/platform/invoices/$id/credit", ['reason' => 'x']);
        self::assertSame(422, $p->status());
        $c = $p->json('POST', "/api/v1/platform/invoices/$id/credit", ['reason' => 'Dubbel aangerekend'])['data']['invoice'];
        self::assertSame(201, $p->status(), $p->last->content());
        self::assertSame(['credit_note', '2026-0002', -2000, '2026-0001', 'Dubbel aangerekend'], [$c['kind'], $c['number'], $c['total_cents'], $c['credits'], $c['note']]);
        $p->json('POST', "/api/v1/platform/invoices/$id/credit", ['reason' => 'Nog eens']);
        self::assertSame(409, $p->status());
        $p->json('POST', '/api/v1/platform/invoices/' . $c['id'] . '/credit', ['reason' => 'Credit van credit']);
        self::assertSame(409, $p->status());
        self::assertSame('HorecaPOS: creditnota 2026-0002', end($this->mailer->sent)['subject']);
        self::assertSame('2026-0002', $this->owner->json('GET', '/api/v1/billing/invoices/' . $id)['data']['invoice']['credited_by']);
        self::assertContains('platform.credit_note', $this->db->query('SELECT action FROM POS_platform_audit')->fetchAll(\PDO::FETCH_COLUMN));

        $q = $p->json('GET', '/api/v1/platform/invoices?year=2026&quarter=4')['data'];
        self::assertSame(['2026-0001', '2026-0002'], array_column($q['invoices'], 'number'));
        $p->json('GET', '/api/v1/platform/invoices?year=2026&quarter=4&format=csv');
        $csv = $p->last->content();
        self::assertStringStartsWith("\xEF\xBB\xBFNummer;Soort;Datum;Klant;", $csv);
        self::assertStringContainsString("2026-0002;creditnota;2026-11-11;VC Factuur;;;Creditnota voor factuur 2026-0001;-20,00;0,00;-20,00;vrijgesteld;2026-0001\r\n", $csv);
        self::assertSame([], $p->json('GET', '/api/v1/platform/invoices?year=2026&quarter=3')['data']['invoices']);

        // Verwijderen van de organisatie: de facturen blijven (7 jaar), zonder koppeling.
        $this->db->query("UPDATE POS_subscriptions SET cancelled_at = '2026-11-11 12:00:00', delete_after = '2026-11-11 12:00:00'");
        $data = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(OrganizationData::class);
        $data->delete($this->o['org'], 'VC Factuur');
        self::assertSame([[null, 'VC Factuur'], [null, 'VC Factuur']], array_map(static fn (array $r): array => [$r[0], json_decode((string) $r[1], true)['name']],
            $this->db->query('SELECT organization_id, customer FROM POS_invoices ORDER BY id')->fetchAll(\PDO::FETCH_NUM)));
    }
}
