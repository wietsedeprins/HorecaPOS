<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Security\Base32;
use App\Services\Security\PasswordHasher;
use App\Services\Security\Totp;
use Tests\Support\TestClient;

/**
 * Sprint 16: hardware. A aanraden (catalogus, partnerlinks, advies op maat), aanvragen via de
 * website zonder account, B kopen (Mollie, factuur met regels, verzenden, annuleren met
 * terugbetaling) en C huren (donderdag–maandag, beschikbaarheid per stuk, borg, schade,
 * printer zonder pc klaarzetten en weer uitschakelen).
 */
final class HardwareTest extends ApiTestCase
{
    private const PW = 'Platform-Wachtwoord-123';
    private const SELLER = [
        'invoicing.seller_name' => 'Omewiet', 'invoicing.seller_legal_form' => 'BV', 'invoicing.seller_address' => 'Kerkstraat 1',
        'invoicing.seller_postcode' => '9000', 'invoicing.seller_city' => 'Gent', 'invoicing.seller_company_number' => '0123.456.789',
    ];

    /** @var array{org: int, location: int, owner: int} */
    private array $o;
    private TestClient $owner;
    private string $secret = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useConfig(true, true);
        $this->o = $this->bootstrapOrganization('Café Hardware');
        $this->owner = $this->login('eigenaar@example.test');
        $this->db->query('INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES (?, ?, ?)', ['wiet@example.test', 'Wiet', (new PasswordHasher())->hash(self::PW)]);
    }

    private function useConfig(bool $sales, bool $rental): void
    {
        $this->appConfig = ['saas.mollie_api_key' => $this->mollie->apiKey, 'app.url' => 'https://app.example.test',
            'saas.hardware_sales' => $sales, 'saas.hardware_rental' => $rental] + self::SELLER;
    }

    private function platform(): TestClient
    {
        $c = $this->client('198.51.100.90');
        $next = $c->json('POST', '/api/v1/platform/login', ['email' => 'wiet@example.test', 'password' => self::PW])['data']['next'];
        if ($next === 'mfa_enroll') {
            $this->secret = (string) Base32::decode(str_replace(' ', '', $c->json('POST', '/api/v1/platform/mfa/enroll')['data']['secret']));
        }
        $c->json('POST', '/api/v1/platform/mfa/verify', ['code' => Totp::code($this->secret, Totp::step($this->clock->now()->getTimestamp()))]);
        self::assertSame(200, $c->status(), $c->last->content());

        return $c;
    }

    /** @return array{printer: int, tablet: int, sale: int, rental: int} */
    private function catalog(TestClient $p): array
    {
        $printer = $p->json('POST', '/api/v1/platform/hardware/products', ['category' => 'printer', 'name' => 'Epson TM-m30III', 'text_nl' => 'Zonder pc.', 'text_fr' => 'Sans PC.',
            'label' => 'tested', 'tested_on' => '2026-11-01', 'direct_print' => true, 'link_url' => 'https://winkel.example.test/tm-m30iii?ref=horecapos', 'link_shop' => 'Winkel'])['data']['id'];
        self::assertSame(201, $p->status(), $p->last->content());
        $tablet = $p->json('POST', '/api/v1/platform/hardware/products', ['category' => 'tablet', 'name' => 'Galaxy Tab A9+', 'label' => 'compatible'])['data']['id'];
        $sale = $p->json('POST', '/api/v1/platform/hardware/bundles', ['kind' => 'sale', 'name' => 'Startpakket', 'price_cents' => 59900, 'shipping_cents' => 1500,
            'items' => [['product_id' => $printer, 'quantity' => 1], ['product_id' => $tablet, 'quantity' => 1]]])['data']['id'];
        self::assertSame(201, $p->status(), $p->last->content());
        $rental = $p->json('POST', '/api/v1/platform/hardware/bundles', ['kind' => 'rental', 'name' => 'Evenementenkoffer', 'price_cents' => 12000, 'deposit_cents' => 50000, 'shipping_cents' => 2500,
            'items' => [['product_id' => $printer, 'quantity' => 1], ['product_id' => $tablet, 'quantity' => 2]]])['data']['id'];
        foreach ([[$printer, 'P-001'], [$tablet, 'T-001'], [$tablet, 'T-002']] as [$product, $serial]) {
            $p->json('POST', '/api/v1/platform/hardware/units', ['product_id' => $product, 'serial' => $serial]);
            self::assertSame(201, $p->status(), $p->last->content());
        }

        return ['printer' => $printer, 'tablet' => $tablet, 'sale' => $sale, 'rental' => $rental];
    }

    private function webhook(string $paymentId): void
    {
        $c = $this->client('203.0.113.50');
        $c->json('POST', '/api/v1/webhooks/hardware', ['id' => $paymentId], false);
        self::assertSame(200, $c->status());
    }

    private function mails(string $like): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM POS_mail_outbox WHERE subject LIKE ?', ['%' . $like . '%'])->fetchColumn();
    }

    public function testCatalogPublicPageAdviceAndRequestsWithoutAccount(): void
    {
        $p = $this->platform();
        $ids = $this->catalog($p);

        // Alleen https-links; foto's alleen echte afbeeldingen tot 500 kB.
        $p->json('PUT', "/api/v1/platform/hardware/products/{$ids['tablet']}", ['category' => 'tablet', 'name' => 'Galaxy Tab A9+', 'link_url' => 'javascript:alert(1)']);
        self::assertSame(422, $p->status());
        $p->json('PUT', "/api/v1/platform/hardware/products/{$ids['printer']}/image", ['image' => base64_encode('<svg onload="alert(1)"/>')]);
        self::assertSame(422, $p->status());
        $png = base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $p->json('PUT', "/api/v1/platform/hardware/products/{$ids['printer']}/image", ['image' => 'data:image/png;base64,' . $png]);
        self::assertSame(200, $p->status(), $p->last->content());
        $img = $this->client();
        $img->json('GET', "/hardware/img/{$ids['printer']}");
        self::assertSame(['image/png', 'nosniff'], [$img->last->header('Content-Type'), $img->last->header('X-Content-Type-Options')]);

        // Publieke pagina (NL en FR): partnerlink als "sponsored", met de uitleg erbij; pakketten met prijs.
        $c = $this->client('198.51.100.61');
        $c->json('GET', '/hardware');
        $html = $c->last->content();
        self::assertSame(200, $c->status());
        self::assertStringContainsString('rel="sponsored noopener"', $html);
        self::assertStringContainsString('partnerlinks', $html);
        self::assertStringContainsString('Werkt zonder pc', $html);
        self::assertStringContainsString('€ 599,00', $html);
        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        preg_match_all('/<script[^>]*src="([^"]+)"/', $html, $scripts);
        self::assertSame(['hardware-site.js'], array_map(static fn (string $s): string => basename((string) parse_url($s, PHP_URL_PATH)), $scripts[1]));
        $c->json('GET', '/fr/hardware');
        self::assertStringContainsString('<html lang="fr-BE">', $c->last->content());
        self::assertStringContainsString('Sans PC.', $c->last->content());

        // Uitgeschakeld (verkoop en verhuur uit): geen pakketten op de site en in Beheer, de catalogus wel.
        $this->useConfig(false, false);
        $c->json('GET', '/hardware');
        self::assertStringNotContainsString('€ 599,00', $c->last->content());
        self::assertStringContainsString('Epson TM-m30III', $c->last->content());

        // Advies op maat: nog geen printer, geen betaalterminal; een evenement binnen 30 dagen.
        $this->db->query("INSERT INTO POS_events (organization_id, location_id, name, starts_on, ends_on) VALUES (?, ?, 'Kermis', '2026-11-28', '2026-11-29')", [$this->o['org'], $this->o['location']]);
        $d = $this->owner->json('GET', '/api/v1/hardware')['data'];
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        $codes = array_column($d['advice'], 'code');
        foreach (['tablet', 'printer', 'terminal', 'rental'] as $code) {
            self::assertContains($code, $codes);
        }
        self::assertSame([], $d['bundles']);
        self::assertTrue($d['can_order']);

        // Een printer via de pc: advies "printen zonder pc".
        $this->owner->json('POST', '/api/v1/printers', ['location_id' => $this->o['location'], 'name' => 'Toog', 'driver' => 'epson_sdp', 'paper_width_mm' => 80]);
        $this->db->query("UPDATE POS_printers SET driver = 'bridge', address = '192.168.1.50', sdp_token_hash = NULL");
        $codes = array_column($this->owner->json('GET', '/api/v1/hardware')['data']['advice'], 'code');
        self::assertContains('direct', $codes);
        self::assertNotContains('printer', $codes);

        // Personeel zonder beheerrechten ziet de hardware niet.
        $this->createUser($this->o['org'], $this->o['location'], 'waiter', 'Kelner', 'kelner@example.test', null, true);
        $waiter = $this->login('kelner@example.test');
        $waiter->json('GET', '/api/v1/hardware');
        self::assertContains($waiter->status(), [401, 403]);

        // Aanvraag zonder account: e-mail naar platformbeheer, ingekort IP-adres; robots (honeypot) stil genegeerd.
        $this->useConfig(true, true);
        $guest = $this->client('203.0.113.77');
        $guest->json('POST', '/api/v1/hardware/requests', ['kind' => 'rental', 'bundle_id' => $ids['rental'], 'name' => 'An Peeters', 'email' => 'an@example.test',
            'organization' => 'KSA Zottegem', 'wanted_date' => '2026-12-03', 'message' => 'Voor ons kerstfeest.', 'lang' => 'nl'], false);
        self::assertSame(201, $guest->status(), $guest->last->content());
        self::assertSame(['203.0.113.0', 'An Peeters'], array_values($this->db->query('SELECT ip_prefix, name FROM POS_hw_requests')->fetch(\PDO::FETCH_NUM)));
        self::assertSame(1, $this->mails('hardware-aanvraag'));
        $guest->json('POST', '/api/v1/hardware/requests', ['kind' => 'advice', 'name' => 'Robot', 'email' => 'bot@example.test', 'website' => 'https://spam.example'], false);
        self::assertSame(201, $guest->status());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_hw_requests')->fetchColumn());
        // Pakket van de verkeerde soort; geen e-mail.
        $guest->json('POST', '/api/v1/hardware/requests', ['kind' => 'order', 'bundle_id' => $ids['rental'], 'name' => 'An', 'email' => 'an@example.test'], false);
        self::assertSame(422, $guest->status());
        $guest->json('POST', '/api/v1/hardware/requests', ['kind' => 'advice', 'name' => 'An', 'email' => 'geen-email'], false);
        self::assertSame(422, $guest->status());
        // Hoogstens 5 per uur per IP-adres.
        for ($i = 0; $i < 4; $i++) {
            $guest->json('POST', '/api/v1/hardware/requests', ['kind' => 'advice', 'name' => 'An ' . $i, 'email' => 'an@example.test'], false);
        }
        $guest->json('POST', '/api/v1/hardware/requests', ['kind' => 'advice', 'name' => 'Nog één', 'email' => 'an@example.test'], false);
        self::assertSame(429, $guest->status());

        // Platformbeheer: behandeld aanduiden; na een jaar gewist.
        $reqId = (int) $this->db->query('SELECT MIN(id) FROM POS_hw_requests')->fetchColumn();
        $p->json('POST', "/api/v1/platform/hardware/requests/$reqId/handled");
        self::assertSame(200, $p->status());
        self::assertNotNull($this->db->query('SELECT handled_at FROM POS_hw_requests WHERE id = ?', [$reqId])->fetchColumn());
        $this->db->query("UPDATE POS_hw_requests SET created_at = '2025-11-01 00:00:00' WHERE id = ?", [$reqId]);
        self::assertSame(1, $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Hardware\HardwareService::class)->prune());

        // Organisaties kunnen het platformbeheer niet gebruiken.
        $this->owner->json('GET', '/api/v1/platform/hardware');
        self::assertSame(401, $this->owner->status());
    }

    public function testOrderIsPaidInvoicedWithLinesShippedAndRefundedOnCancel(): void
    {
        $p = $this->platform();
        $ids = $this->catalog($p);

        // Verzenden zonder adres: geweigerd. Met adres: naar de betaalpagina van Mollie.
        $this->owner->json('POST', '/api/v1/hardware/orders', ['delivery' => 'ship', 'lines' => [['bundle_id' => $ids['sale'], 'quantity' => 2]]]);
        self::assertSame(422, $this->owner->status());
        $r = $this->owner->json('POST', '/api/v1/hardware/orders', ['delivery' => 'ship', 'address' => 'Dorpsstraat 1, 9620 Zottegem', 'phone' => '0470 00 00 00',
            'lines' => [['bundle_id' => $ids['sale'], 'quantity' => 2]]])['data'];
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());
        self::assertStringStartsWith('https://', $r['checkout_url']);
        $pid = $this->mollie->lastPaymentId();
        self::assertSame('121300', str_replace('.', '', (string) $this->mollie->payments[$pid]['amount']['value']), '2 × 599 + 15 verzending');

        // Betaald (webhook; de inhoud wordt niet vertrouwd, de status wordt opgevraagd): factuur met regels.
        $this->webhook($pid);
        self::assertSame('ordered', $this->db->query('SELECT status FROM POS_hw_orders')->fetchColumn(), 'Nog niet betaald');
        $this->mollie->pay($pid);
        $this->webhook($pid);
        $this->webhook($pid); // twee keer: één factuur
        self::assertSame('paid', $this->db->query('SELECT status FROM POS_hw_orders')->fetchColumn());
        $inv = $this->db->query('SELECT id, total_cents FROM POS_invoices WHERE mollie_payment_id = ?', [$pid])->fetchAll();
        self::assertCount(1, $inv);
        self::assertSame(121300, (int) $inv[0]['total_cents']);
        $lines = $this->db->query('SELECT description, quantity, unit_price_cents, total_cents FROM POS_invoice_lines WHERE invoice_id = ? ORDER BY id', [$inv[0]['id']])->fetchAll(\PDO::FETCH_NUM);
        self::assertSame([['Hardware: Startpakket', 2, 59900, 119800], ['Verzendkosten', 1, 1500, 1500]], array_map(static fn (array $l): array => [$l[0], (int) $l[1], (int) $l[2], (int) $l[3]], $lines));
        $shown = $this->owner->json('GET', '/api/v1/billing/invoices/' . $inv[0]['id'])['data']['invoice'];
        self::assertCount(2, $shown['lines']);
        self::assertSame(1, $this->mails('HorecaPOS: bestelling 1 betaald'));
        self::assertSame(1, $this->mails('hardwarebestelling 1 betaald'));

        // Platformbeheer: verzonden met volgnummer, dan geleverd. Daarna niet meer te annuleren.
        $orderId = (int) $this->db->query('SELECT id FROM POS_hw_orders')->fetchColumn();
        $p->json('POST', "/api/v1/platform/hardware/orders/$orderId/deliver");
        self::assertSame(409, $p->status());
        $p->json('POST', "/api/v1/platform/hardware/orders/$orderId/ship", ['tracking' => '3SBPOST123']);
        self::assertSame(['shipped', '3SBPOST123'], array_values($this->db->query('SELECT status, tracking FROM POS_hw_orders')->fetch(\PDO::FETCH_NUM)));
        self::assertSame(1, $this->mails('verzonden'));
        $this->owner->json('POST', "/api/v1/hardware/orders/$orderId/cancel");
        self::assertSame(409, $this->owner->status());
        $p->json('POST', "/api/v1/platform/hardware/orders/$orderId/deliver");
        self::assertSame('delivered', $this->db->query('SELECT status FROM POS_hw_orders')->fetchColumn());

        // Tweede bestelling, betaald en geannuleerd: alles terug en een creditnota.
        $this->owner->json('POST', '/api/v1/hardware/orders', ['delivery' => 'pickup', 'lines' => [['bundle_id' => $ids['sale'], 'quantity' => 1]]]);
        $pid2 = $this->mollie->lastPaymentId();
        $this->mollie->pay($pid2);
        $list = $this->owner->json('GET', '/api/v1/hardware')['data']['orders']; // terugkeer van de betaalpagina werkt ook zonder webhook
        self::assertSame('paid', $list[0]['status']);
        self::assertSame(59900, $list[0]['total_cents'], 'Afhalen: geen verzendkosten');
        $this->owner->json('POST', '/api/v1/hardware/orders/' . $list[0]['id'] . '/cancel');
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertSame(['payment' => $pid2, 'amount' => '599.00'], end($this->mollie->refunds));
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM POS_invoices WHERE kind = 'credit_note'")->fetchColumn());

        // Een andere vereniging ziet en annuleert niets van deze.
        $this->bootstrapOrganization('Café Ander', 'ander@example.test');
        $other = $this->login('ander@example.test', self::PASSWORD, '198.51.100.11');
        self::assertSame([], $other->json('GET', '/api/v1/hardware')['data']['orders']);
        $other->json('POST', "/api/v1/hardware/orders/$orderId/cancel");
        self::assertSame(404, $other->status());

        // Verkoop uit: bestellen geweigerd.
        $this->useConfig(false, true);
        $this->owner->json('POST', '/api/v1/hardware/orders', ['delivery' => 'pickup', 'lines' => [['bundle_id' => $ids['sale'], 'quantity' => 1]]]);
        self::assertSame(409, $this->owner->status());
    }

    public function testRentalThursdayToMondayWithAvailabilityDepositDamageAndPrinterWithoutPc(): void
    {
        $p = $this->platform();
        $ids = $this->catalog($p);
        // Vandaag is woensdag 11/11: donderdag 12/11 is te vroeg, 19/11 is de eerste.
        $periods = $this->owner->json('GET', '/api/v1/hardware/periods?bundle_id=' . $ids['rental'])['data']['periods'];
        self::assertSame(['2026-11-19', '2026-11-23', true], [$periods[0]['starts_on'], $periods[0]['ends_on'], $periods[0]['available']]);
        $this->owner->json('POST', '/api/v1/hardware/rentals', ['bundle_id' => $ids['rental'], 'starts_on' => '2026-11-12', 'delivery' => 'pickup']);
        self::assertSame(422, $this->owner->status());
        $this->owner->json('POST', '/api/v1/hardware/rentals', ['bundle_id' => $ids['rental'], 'starts_on' => '2026-11-20', 'delivery' => 'pickup']);
        self::assertSame(422, $this->owner->status(), 'Geen donderdag');

        // Reserveren: huur + borg + verzending in één betaling.
        $r = $this->owner->json('POST', '/api/v1/hardware/rentals', ['bundle_id' => $ids['rental'], 'starts_on' => '2026-11-19', 'delivery' => 'ship', 'address' => 'Dorpsstraat 1, 9620 Zottegem'])['data'];
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());
        $pid = $this->mollie->lastPaymentId();
        self::assertSame('645.00', $this->mollie->payments[$pid]['amount']['value']);
        self::assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM POS_hw_rental_units WHERE rental_id = ?', [$r['id']])->fetchColumn());

        // Een andere vereniging: dezelfde week is bezet (één printer), de week erna niet.
        $this->bootstrapOrganization('Café Ander', 'ander@example.test');
        $other = $this->login('ander@example.test', self::PASSWORD, '198.51.100.11');
        $other->json('POST', '/api/v1/hardware/rentals', ['bundle_id' => $ids['rental'], 'starts_on' => '2026-11-19', 'delivery' => 'pickup']);
        self::assertSame(409, $other->status());
        self::assertFalse($other->json('GET', '/api/v1/hardware/periods?bundle_id=' . $ids['rental'])['data']['periods'][0]['available']);
        // Niet betaald binnen het uur: de stuks komen vrij.
        $this->db->query('UPDATE POS_hw_rentals SET created_at = created_at - INTERVAL 61 MINUTE');
        $other->json('POST', '/api/v1/hardware/rentals', ['bundle_id' => $ids['rental'], 'starts_on' => '2026-11-19', 'delivery' => 'pickup']);
        self::assertSame(201, $other->status(), $other->last->content());
        $otherPid = $this->mollie->lastPaymentId();
        // De eerste reservering wordt toch nog betaald: betaald is betaald, platformbeheer lost het op.
        $this->mollie->pay($otherPid);
        $this->webhook($otherPid);
        $this->mollie->fail($pid, 'expired');
        $this->webhook($pid);
        self::assertSame('cancelled', $this->db->query('SELECT status FROM POS_hw_rentals WHERE id = ?', [$r['id']])->fetchColumn());

        // De andere vereniging betaalde: factuur voor huur en verzending, niet voor de borg.
        $rental = (int) $this->db->query("SELECT id FROM POS_hw_rentals WHERE status = 'paid'")->fetchColumn();
        $otherOrg = (int) $this->db->query("SELECT id FROM POS_organizations WHERE name = 'Café Ander'")->fetchColumn();
        self::assertSame(12000, (int) $this->db->query('SELECT total_cents FROM POS_invoices WHERE mollie_payment_id = ?', [$otherPid])->fetchColumn(), 'Afhalen: alleen huur');
        self::assertSame(1, $this->mails('huur do 19/11 – ma 23/11/2026 bevestigd'));

        // Meegegeven: de printer zonder pc staat klaar bij de vereniging, met een werkend adres.
        $out = $p->json('POST', "/api/v1/platform/hardware/rentals/$rental/out")['data'];
        self::assertSame(200, $p->status(), $p->last->content());
        self::assertCount(1, $out['printers']);
        self::assertSame('P-001', $out['printers'][0]['serial']);
        $token = substr($out['printers'][0]['sdp_url'], strlen('https://app.example.test/api/v1/print/sdp/'));
        $printer = $this->client('192.0.2.10');
        $printer->json('POST', '/api/v1/print/sdp/' . $token, ['ConnectionType' => 'GetRequest'], false);
        self::assertSame(200, $printer->status());
        $printerRow = $this->db->query("SELECT id, organization_id, driver, is_active FROM POS_printers WHERE name LIKE 'Huur %'")->fetch(\PDO::FETCH_NUM);
        self::assertSame([$otherOrg, 'epson_sdp', 1], [(int) $printerRow[1], $printerRow[2], (int) $printerRow[3]]);

        // Herinnering de dag voor het terugbrengen (zondag 22/11).
        $this->clock->advance((new \DateTimeImmutable('2026-11-22 09:00:00', new \DateTimeZone('UTC')))->getTimestamp() - $this->clock->now()->getTimestamp());
        $p = $this->platform(); // nieuwe dag, nieuwe sessies
        $this->owner = $this->login('eigenaar@example.test');
        $hk = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Hardware\RentalService::class);
        self::assertGreaterThanOrEqual(1, $hk->housekeeping());
        self::assertSame(0, $hk->housekeeping(), 'Eén keer herinneren');
        self::assertSame(1, $this->mails('morgen huurmateriaal terug'));

        // Terug ontvangen, afsluiten met schade: borg min schade terug, schadefactuur, printer uit.
        $p->json('POST', "/api/v1/platform/hardware/rentals/$rental/close", ['damage_cents' => 2000]);
        self::assertSame(409, $p->status(), 'Eerst terug ontvangen');
        $unit = (int) $this->db->query("SELECT id FROM POS_hw_units WHERE serial = 'T-001'")->fetchColumn();
        $p->json('POST', "/api/v1/platform/hardware/rentals/$rental/returned", ['checklist' => [['unit_id' => $unit, 'ok' => false, 'note' => 'Scherm gebarsten'], ['unit_id' => 999999, 'ok' => true]]]);
        self::assertSame(200, $p->status(), $p->last->content());
        self::assertCount(1, json_decode((string) $this->db->query('SELECT checklist FROM POS_hw_rentals WHERE id = ?', [$rental])->fetchColumn(), true));
        $p->json('POST', "/api/v1/platform/hardware/rentals/$rental/close", ['damage_cents' => 7500]);
        self::assertSame(422, $p->status(), 'Schade beschrijven');
        $p->json('POST', "/api/v1/platform/hardware/rentals/$rental/close", ['damage_cents' => 7500, 'damage_note' => 'Scherm tablet T-001 gebarsten']);
        self::assertSame(200, $p->status(), $p->last->content());
        self::assertSame(['payment' => $otherPid, 'amount' => '425.00'], end($this->mollie->refunds));
        self::assertSame(['closed', 7500, 42500], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, array_values($this->db->query('SELECT status, damage_cents, deposit_refunded_cents FROM POS_hw_rentals WHERE id = ?', [$rental])->fetch(\PDO::FETCH_NUM))));
        self::assertSame(7500, (int) $this->db->query("SELECT total_cents FROM POS_invoices WHERE organization_id = ? AND mollie_payment_id IS NULL AND kind = 'invoice'", [$otherOrg])->fetchColumn());
        self::assertSame([0, null], array_values(array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $this->db->query('SELECT is_active, sdp_token_hash FROM POS_printers WHERE id = ?', [$printerRow[0]])->fetch(\PDO::FETCH_NUM))));
        $printer->json('POST', '/api/v1/print/sdp/' . $token, ['ConnectionType' => 'GetRequest'], false);
        self::assertSame(404, $printer->status(), 'Sleutel van de huurprinter werkt niet meer');

        // Verhuur uit: boeken geweigerd; de eerste vereniging ziet haar geannuleerde (onbetaalde) reservering niet.
        $this->useConfig(true, false);
        $this->owner->json('POST', '/api/v1/hardware/rentals', ['bundle_id' => $ids['rental'], 'starts_on' => '2026-12-03', 'delivery' => 'pickup']);
        self::assertSame(409, $this->owner->status());
        self::assertSame([], $this->owner->json('GET', '/api/v1/hardware')['data']['rentals']);
    }
}
