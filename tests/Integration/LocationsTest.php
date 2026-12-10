<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 17: meerdere vestigingen. Toevoegen (met bevestiging van de nieuwe maandprijs), niet
 * tijdens de proef, maximum, sluiten (alleen lezen, toestellen ingetrokken), heropenen,
 * verwijderen zonder historiek, toeslag per extra vestiging en QR per vestiging (Mollie bijgewerkt,
 * factuur met regels), rollen per vestiging, rapport over alle vestigingen, platformbeheer.
 */
final class LocationsTest extends ApiTestCase
{
    private const SELLER = [
        'invoicing.seller_name' => 'Omewiet', 'invoicing.seller_address' => 'Kerkstraat 1', 'invoicing.seller_city' => 'Gent', 'invoicing.seller_company_number' => '0123.456.789',
    ];

    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    private function paidClub(): void
    {
        $this->appConfig = ['saas.mollie_api_key' => $this->mollie->apiKey, 'app.url' => 'https://app.example.test'] + self::SELLER;
        $this->o = $this->bootstrapOrganization('VC Twee Zalen');
        $this->db->query("UPDATE POS_subscriptions SET complimentary = 0, module_qr_complimentary = 0, trial_ends_at = '2026-11-26 12:00:00'");
        $this->owner = $this->login('eigenaar@example.test');
    }

    private function subscribe(): string
    {
        $this->owner->json('POST', '/api/v1/billing/start');
        $this->mollie->pay($this->mollie->lastPaymentId());
        $this->owner->json('GET', '/api/v1/billing');
        self::assertSame('active', $this->owner->json('GET', '/api/v1/billing')['data']['status']);

        return (string) $this->db->query('SELECT mollie_subscription_id FROM POS_subscriptions')->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function add(string $name, ?int $confirm = null): ?array
    {
        return $this->owner->json('POST', '/api/v1/organization/locations', ['name' => $name, 'city' => 'Gent'] + ($confirm !== null ? ['confirm_monthly_cents' => $confirm] : []));
    }

    public function testExtraLocationCostsExtraFromTheNextPaymentAndNotDuringTrial(): void
    {
        $this->paidClub();
        // Proef: geen extra vestigingen (keuze uitbater).
        $this->add('Zaal Noord');
        self::assertSame([409, 'trial'], [$this->owner->status(), $this->owner->last ? json_decode($this->owner->last->content(), true)['error']['code'] ?? null : null]);

        $sub = $this->subscribe();
        self::assertSame('20.00', $this->mollie->subscriptions[$sub]['amount']['value']);
        $ov = $this->owner->json('GET', '/api/v1/organization/locations')['data'];
        self::assertSame([2000, 3000], [$ov['quote_add']['before_cents'], $ov['quote_add']['after_cents']]);

        // Zonder bevestiging van de nieuwe prijs: geweigerd; met een fout bedrag ook.
        $this->add('Zaal Noord');
        self::assertSame(409, $this->owner->status());
        $this->add('Zaal Noord', 2500);
        self::assertSame(409, $this->owner->status());
        $id = $this->add('Zaal Noord', 3000)['data']['id'];
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());

        // Mollie-abonnement bijgewerkt (vanaf de volgende betaling), e-mail, audit.
        self::assertSame('30.00', $this->mollie->subscriptions[$sub]['amount']['value']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM POS_mail_outbox WHERE subject = 'HorecaPOS: nieuwe maandprijs € 30,00'")->fetchColumn());
        self::assertContains('location.created', $this->auditActions($this->o['org']));
        self::assertContains('billing.price_changed', $this->auditActions($this->o['org']));
        // De eigenaar is er eigenaar, er is een zaal.
        $me = $this->owner->json('GET', '/api/v1/auth/me')['data'];
        $noord = array_values(array_filter($me['locations'], static fn (array $l): bool => $l['id'] === $id))[0];
        self::assertSame(['owner', false], [$noord['role']['code'], $noord['closed']]);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_floor_areas WHERE location_id = ?', [$id])->fetchColumn());

        // QR-module per vestiging: module nemen = 1 × € 10; QR aan in twee vestigingen = 2 × € 10.
        $this->owner->json('POST', '/api/v1/billing/modules/qr', ['on' => true]);
        self::assertSame('40.00', $this->mollie->subscriptions[$sub]['amount']['value']);
        foreach ([$this->o['location'], $id] as $loc) {
            $this->owner->json('PUT', '/api/v1/qr/settings?location_id=' . $loc, ['enabled' => true]);
            self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        }
        self::assertSame('50.00', $this->mollie->subscriptions[$sub]['amount']['value']);
        $view = $this->owner->json('GET', '/api/v1/billing')['data'];
        self::assertSame([['Abonnement HorecaPOS', 2000], ['Extra vestiging', 1000], ['Module QR-bestellen × 2 vestigingen', 2000]],
            array_map(static fn (array $p): array => [$p['description'], $p['amount_cents']], $view['parts']));
        self::assertSame(5000, $view['monthly_cents']);

        // Volgende maandbetaling: factuur met een regel per onderdeel.
        $pid = $this->mollie->recurring($sub);
        $hook = $this->client('203.0.113.9');
        $hook->json('POST', '/api/v1/webhooks/billing', ['id' => $pid], false);
        $inv = (int) $this->db->query('SELECT id FROM POS_invoices WHERE mollie_payment_id = ?', [$pid])->fetchColumn();
        $lines = $this->db->query('SELECT description, total_cents FROM POS_invoice_lines WHERE invoice_id = ? ORDER BY id', [$inv])->fetchAll(\PDO::FETCH_NUM);
        self::assertSame(['Abonnement HorecaPOS, 1 maand', 'Extra vestiging, 1 maand', 'Module QR-bestellen × 2 vestigingen, 1 maand'],
            array_map(static fn (array $l): string => (string) preg_replace('/ \(.*\)$/', '', $l[0]), $lines));
        self::assertSame(5000, array_sum(array_map(static fn (array $l): int => (int) $l[1], $lines)));
        self::assertCount(3, $this->owner->json('GET', "/api/v1/billing/invoices/$inv")['data']['invoice']['lines'], 'Regels zichtbaar op de factuur');

        // Sluiten: bevestigen met de naam; daarna minder te betalen (en QR van die vestiging uit).
        $this->owner->json('POST', "/api/v1/organization/locations/$id/close", ['confirm' => 'fout']);
        self::assertSame(409, $this->owner->status());
        $this->owner->json('POST', "/api/v1/organization/locations/$id/close", ['confirm' => 'Zaal Noord']);
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertSame('30.00', $this->mollie->subscriptions[$sub]['amount']['value'], 'Basis + QR in 1 vestiging');
        // De laatste vestiging kan niet dicht.
        $hoofd = (string) $this->db->query('SELECT name FROM POS_locations WHERE id = ?', [$this->o['location']])->fetchColumn();
        $this->owner->json('POST', "/api/v1/organization/locations/{$this->o['location']}/close", ['confirm' => $hoofd]);
        self::assertSame(409, $this->owner->status());

        // Heropenen kost weer (bevestigen).
        $this->owner->json('POST', "/api/v1/organization/locations/$id/reopen");
        self::assertSame(409, $this->owner->status());
        $this->owner->json('POST', "/api/v1/organization/locations/$id/reopen", ['confirm_monthly_cents' => 4000]);
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertSame('40.00', $this->mollie->subscriptions[$sub]['amount']['value']);

        // Platformbeheer: extra vestigingen gratis → Mollie bijgewerkt.
        $this->db->query("UPDATE POS_subscriptions SET locations_complimentary = 1");
        self::assertSame(3000, $this->owner->json('GET', '/api/v1/billing')['data']['monthly_cents']);
    }

    public function testMaximumClosingKeepsHistoryReadOnlyAndDeleteOnlyWithoutHistory(): void
    {
        // Gratis vereniging (zoals Café De Hoek): vestigingen erbij zonder kost en zonder bevestiging.
        $this->appConfig = ['saas.max_locations' => 3];
        $this->o = $this->bootstrapOrganization('Café Drie');
        $this->owner = $this->login('eigenaar@example.test');
        $b = $this->add('Feestzaal')['data']['id'];
        self::assertSame(201, $this->owner->status(), $this->owner->last->content());
        $c = $this->add('Terras')['data']['id'];
        $this->add('Kelder');
        self::assertSame(409, $this->owner->status(), 'Maximum 3');
        $this->add('feestzaal');
        self::assertContains($this->owner->status(), [409, 422], 'Naam bestaat al');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_mail_outbox')->fetchColumn(), 'Gratis: geen prijsmail');

        // Verkopen in de feestzaal (toestel, kassa, ticket).
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $b, 'name' => 'Kassa feestzaal', 'type' => 'tablet'])['data']['pairing_code'];
        $staff = $this->createUser($this->o['org'], $b, 'manager', 'Kassa B', null, '593712');
        $d = $this->client('198.51.100.70');
        $d->json('POST', '/api/v1/device/pair', ['code' => $code]);
        $d->json('POST', '/api/v1/device/staff/login', ['user_id' => $staff, 'pin' => '593712']);
        self::assertSame(200, $d->status(), $d->last->content());
        $bar = (int) $this->db->query("SELECT id FROM POS_production_areas WHERE organization_id = ? AND name = 'Bar'", [$this->o['org']])->fetchColumn();
        $cat = $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken'])['data']['id'];
        $this->owner->json('POST', '/api/v1/catalog/products', ['category_id' => $cat, 'production_area_id' => $bar, 'name' => 'Pils',
            'tax_label_eat_in' => 'A', 'tax_label_take_away' => 'A', 'variants' => [['price_cents' => 250]]]);
        $variant = (int) $this->db->query('SELECT id FROM POS_product_variants WHERE organization_id = ?', [$this->o['org']])->fetchColumn();
        $d->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        $order = $d->json('POST', '/api/v1/pos/orders/' . Uuid::v7() . '/sends', ['batch_uuid' => Uuid::v7(), 'order' => ['order_type' => 'counter'],
            'lines' => [['variant_id' => $variant, 'quantity' => 2]]])['data'];
        self::assertSame(201, $d->status(), $d->last->content());

        // Sluiten met open bestelling of open kassalade: geweigerd.
        $this->owner->json('POST', "/api/v1/organization/locations/$b/close", ['confirm' => 'Feestzaal']);
        self::assertSame(409, $this->owner->status());
        $d->json('POST', '/api/v1/pos/tickets', ['ticket_uuid' => Uuid::v7(), 'lines' => [['order_line_id' => $order['sends'][0]['lines'][0]['id'], 'quantity' => 2]],
            'payments' => [['method' => 'cash', 'tendered_cents' => 500]]]);
        self::assertSame(201, $d->status(), $d->last->content());
        $this->owner->json('POST', "/api/v1/organization/locations/$b/close", ['confirm' => 'Feestzaal']);
        self::assertSame([409, 'cash_open'], [$this->owner->status(), json_decode($this->owner->last->content(), true)['error']['code']]);
        $expected = $d->json('GET', '/api/v1/pos/cash')['data']['session']['expected_cents'];
        $d->json('POST', '/api/v1/pos/cash/close', ['counted_cents' => $expected, 'counts' => []]);
        $d->json('POST', '/api/v1/pos/reports/z');
        self::assertSame(201, $d->status(), $d->last->content());

        // Rapport over alle vestigingen.
        $all = $this->owner->json('GET', '/api/v1/analytics/locations?from=2026-11-01&to=2026-11-30')['data'];
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertCount(3, $all['locations']);
        self::assertSame([1, 500], [$all['total']['sale_count'], $all['total']['sales_cents']]);

        // Verwijderen met historiek: niet; sluiten wel. Het toestel is ingetrokken, de kassa werkt niet meer.
        $this->owner->json('POST', "/api/v1/organization/locations/$b/delete");
        self::assertSame(409, $this->owner->status());
        $this->owner->json('POST', "/api/v1/organization/locations/$b/close", ['confirm' => 'Feestzaal']);
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertSame('revoked', $this->db->query('SELECT status FROM POS_devices WHERE location_id = ?', [$b])->fetchColumn());
        $d->json('GET', '/api/v1/pos/cash');
        self::assertContains($d->status(), [401, 403]);

        // Gesloten: alleen nog lezen. Rapporten en het journaal wel, toestellen of zaalplan niet.
        $me = $this->owner->json('GET', '/api/v1/auth/me')['data'];
        $closed = array_values(array_filter($me['locations'], static fn (array $l): bool => $l['id'] === $b))[0];
        self::assertTrue($closed['closed']);
        self::assertContains('reports.view', $closed['permissions']);
        self::assertNotContains('devices.manage', $closed['permissions']);
        self::assertSame(500, $this->owner->json("GET", "/api/v1/analytics/overview?location_id=$b&from=2026-11-01&to=2026-11-30")['data']['sales_cents']);
        $this->owner->json('POST', '/api/v1/devices', ['location_id' => $b, 'name' => 'Nieuw', 'type' => 'tablet']);
        self::assertSame(403, $this->owner->status());
        $this->owner->json('PUT', "/api/v1/qr/settings?location_id=$b", ['enabled' => true]);
        self::assertSame(403, $this->owner->status());
        self::assertCount(3, $this->owner->json('GET', '/api/v1/analytics/locations?from=2026-11-01&to=2026-11-30')['data']['locations'], 'Gesloten blijft in het rapport');

        // Verwijderen zonder historiek (per vergissing aangemaakt).
        $this->owner->json('POST', "/api/v1/organization/locations/$c/delete");
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertFalse($this->db->query('SELECT 1 FROM POS_locations WHERE id = ?', [$c])->fetchColumn());

        // Een manager (geen eigenaar) beheert geen vestigingen.
        $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Manager', 'manager@example.test', null, true);
        $m = $this->login('manager@example.test', self::PASSWORD, '198.51.100.71');
        $m->json('POST', '/api/v1/organization/locations', ['name' => 'Stiekem']);
        self::assertSame(403, $m->status());
        // Rollen per vestiging: de manager krijgt ook een rol in de feestzaal (gesloten) en elders niets.
        $mgr = (int) $this->db->query("SELECT id FROM POS_users WHERE email = 'manager@example.test'")->fetchColumn();
        $role = $this->roleId($this->o['org'], 'waiter');
        $roles = ['roles' => [['location_id' => $this->o['location'], 'role_id' => $this->roleId($this->o['org'], 'manager')], ['location_id' => $b, 'role_id' => $role]]];
        $this->owner->json('PUT', "/api/v1/users/$mgr/roles", $roles);
        self::assertSame(403, $this->owner->status(), 'Gesloten vestiging: geen nieuwe rollen');
        $this->owner->json('POST', "/api/v1/organization/locations/$b/reopen");
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        $this->owner->json('PUT', "/api/v1/users/$mgr/roles", $roles);
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        $m = $this->login('manager@example.test', self::PASSWORD, '198.51.100.73');
        $ml = array_column($m->json('GET', '/api/v1/auth/me')['data']['locations'], 'role', 'id');
        self::assertSame(['manager', 'waiter'], [$ml[$this->o['location']]['code'], $ml[$b]['code']]);

        // Een andere vereniging ziet of sluit niets hiervan.
        $this->bootstrapOrganization('Café Ander', 'ander@example.test');
        $other = $this->login('ander@example.test', self::PASSWORD, '198.51.100.72');
        self::assertCount(1, $other->json('GET', '/api/v1/organization/locations')['data']['locations']);
        $other->json('POST', "/api/v1/organization/locations/$b/reopen");
        self::assertSame(404, $other->status());
    }
}
