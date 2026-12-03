<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Uuid;
use Tests\Support\TestClient;

/**
 * Sprint 10: abonnement via Mollie (proef 15 dagen, € 20/maand, respijt 14 dagen, alleen lezen,
 * opzeggen met 90 dagen bewaren), met een nagebootste Mollie-API.
 */
final class BillingApiTest extends ApiTestCase
{
    private TestClient $owner;
    /** @var array{org: int, location: int, owner: int} */
    private array $o;

    private function setUpClub(): void
    {
        $this->appConfig = ['saas.mollie_api_key' => $this->mollie->apiKey, 'app.url' => 'https://app.example.test'];
        $this->o = $this->bootstrapOrganization('VC Proef');
        // Een zelf aangemelde vereniging: niet gratis, proef tot 26/11 (het is 11/11 12:00).
        $this->db->query("UPDATE POS_subscriptions SET complimentary = 0, trial_ends_at = '2026-11-26 12:00:00' WHERE organization_id = ?", [$this->o['org']]);
        $this->owner = $this->login('eigenaar@example.test');
    }

    private function billingStatus(): string
    {
        return $this->owner->json('GET', '/api/v1/billing')['data']['status'];
    }

    private function relogin(): void
    {
        $this->owner = $this->login('eigenaar@example.test');
    }

    public function testTrialFirstPaymentMandateSubscriptionAndRecurringPayments(): void
    {
        $this->setUpClub();
        $v = $this->owner->json('GET', '/api/v1/billing')['data'];
        self::assertSame(['trial', true, 2000, true, true, false], [$v['status'], $v['can_write'], $v['price_cents'], $v['configured'], $v['test_mode'], $v['subscribed']]);

        // Starten: Mollie-klant en een eerste betaling van € 20,00 met terugkeer naar Beheer.
        $url = $this->owner->json('POST', '/api/v1/billing/start')['data']['checkout_url'];
        self::assertSame(200, $this->owner->status(), $this->owner->last->content());
        self::assertStringStartsWith('https://www.mollie.com/checkout/', $url);
        $customer = array_values($this->mollie->customers)[0];
        self::assertSame(['VC Proef', 'eigenaar@example.test'], [$customer['name'], $customer['email']]);
        $tr = $this->mollie->lastPaymentId();
        $first = $this->mollie->payments[$tr];
        self::assertSame([['currency' => 'EUR', 'value' => '20.00'], 'first', $customer['id'], 'https://app.example.test/beheer?abonnement=terug', 'https://app.example.test/api/v1/webhooks/billing'],
            [$first['amount'], $first['sequenceType'], $first['customerId'], $first['redirectUrl'], $first['webhookUrl']]);
        self::assertSame('trial', $this->billingStatus(), 'Nog niet betaald');

        // Betaald (Bancontact) → terug in Beheer: domiciliëring + maandabonnement vanaf het einde van de proef.
        $this->mollie->pay($tr);
        $v = $this->owner->json('GET', '/api/v1/billing')['data'];
        self::assertSame(['active', '2026-12-26 12:00:00.000', true], [$v['status'], $v['paid_until'], $v['subscribed']]);
        $sub = array_values($this->mollie->subscriptions)[0];
        self::assertSame([['currency' => 'EUR', 'value' => '20.00'], '1 month', '2026-12-26', 'https://app.example.test/api/v1/webhooks/billing'], [$sub['amount'], $sub['interval'], $sub['startDate'], $sub['webhookUrl']]);
        self::assertSame([['first', 'paid', 2000]], array_map(static fn (array $p): array => [$p['type'], $p['status'], $p['amount_cents']], $v['payments']));
        $this->owner->json('POST', '/api/v1/billing/start');
        self::assertSame(409, $this->owner->status(), 'Loopt al');

        // Een maand later: Mollie int € 20 en meldt het via de webhook (inhoud wordt niet vertrouwd).
        $this->clock->advance(46 * 86400); // 27/12
        $this->relogin();
        self::assertSame('past_due', $this->billingStatus(), 'Vervaldag voorbij, betaling nog niet binnen');
        $rec = $this->mollie->recurring($sub['id']);
        $hook = $this->client('203.0.113.20');
        $hook->json('POST', '/api/v1/webhooks/billing', ['id' => 'tr_onbekend123'], false);
        self::assertSame(200, $hook->status());
        $hook->json('POST', '/api/v1/webhooks/billing', ['id' => $rec], false);
        $hook->json('POST', '/api/v1/webhooks/billing', ['id' => $rec], false); // twee keer: één keer verwerkt
        $v = $this->owner->json('GET', '/api/v1/billing')['data'];
        self::assertSame(['active', '2027-01-26 12:00:00.000'], [$v['status'], $v['paid_until']], 'Vanaf de vervaldag, niet vanaf de betaling');
        self::assertCount(2, $v['payments']);
        self::assertSame(2, count(array_filter($this->auditActions($this->o['org']), static fn (string $a): bool => $a === 'billing.paid')), 'Eerste betaling + één maandbetaling');

        // Mislukte maandbetaling: melding per e-mail, nog 14 dagen respijt.
        $this->clock->advance(31 * 86400); // 27/1
        $failed = $this->mollie->recurring($sub['id'], 'failed');
        $hook->json('POST', '/api/v1/webhooks/billing', ['id' => $failed], false);
        $this->relogin();
        self::assertSame('past_due', $this->billingStatus());
        self::assertSame('HorecaPOS: betaling mislukt', end($this->mailer->sent)['subject']);
    }

    public function testReadOnlyAfterGraceBlocksTillAndChangesButNotReadingOrExport(): void
    {
        $this->setUpClub();
        $code = $this->owner->json('POST', '/api/v1/devices', ['location_id' => $this->o['location'], 'name' => 'Toog', 'type' => 'tablet'])['data']['pairing_code'];
        $manager = $this->createUser($this->o['org'], $this->o['location'], 'manager', 'Mia', null, '593712');
        $tablet = $this->client('192.0.2.60');
        $tablet->json('POST', '/api/v1/device/pair', ['code' => $code]);

        // Proef + 14 dagen respijt voorbij (26/11 + 14 = 10/12): alleen lezen.
        $this->clock->advance(30 * 86400); // 11/12
        $this->relogin();
        self::assertSame('read_only', $this->billingStatus());
        $tablet->forgetCsrf();
        $tablet->json('POST', '/api/v1/device/staff/login', ['user_id' => $manager, 'pin' => '593712']);
        self::assertSame(200, $tablet->status(), 'Aanmelden op de kassa mag');
        $tablet->json('GET', '/api/v1/pos/floor');
        self::assertSame(200, $tablet->status(), 'Lezen mag');
        $tablet->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        self::assertSame(402, $tablet->status());
        self::assertSame('subscription_inactive', json_decode($tablet->last->content(), true)['error']['code']);
        $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken']);
        self::assertSame(402, $this->owner->status(), 'Beheer: niets wijzigen');
        $this->owner->json('GET', '/api/v1/catalog/admin');
        self::assertSame(200, $this->owner->status());
        $this->owner->json('GET', '/api/v1/archive/download?location_id=' . $this->o['location'] . '&period=2026-11');
        self::assertSame(200, $this->owner->status(), 'Archief blijft beschikbaar');

        // In orde brengen kan altijd: nieuwe eerste betaling → weer actief, vanaf nu (lange onderbreking).
        $url = $this->owner->json('POST', '/api/v1/billing/start')['data']['checkout_url'] ?? null;
        self::assertNotNull($url, $this->owner->last->content());
        $this->mollie->pay($this->mollie->lastPaymentId());
        self::assertSame('active', $this->billingStatus());
        $tablet->json('POST', '/api/v1/pos/cash/open', ['opening_float_cents' => 5000]);
        self::assertSame(201, $tablet->status(), $tablet->last->content());
        self::assertStringStartsWith('2027-01-11 12:00', $this->owner->json('GET', '/api/v1/billing')['data']['paid_until'], 'Een maand vanaf nu (aanmelden schuift de klok enkele seconden op)');
    }

    public function testCancelKeepsWritingUntilPeriodEndThenReadOnlyFor90Days(): void
    {
        $this->setUpClub();
        $this->owner->json('POST', '/api/v1/billing/start');
        $this->mollie->pay($this->mollie->lastPaymentId());
        self::assertSame('active', $this->billingStatus());
        $sub = array_key_first($this->mollie->subscriptions);

        $this->owner->json('POST', '/api/v1/billing/cancel', ['confirm' => 'ja']);
        self::assertSame(409, $this->owner->status(), 'Bevestigen met OPZEGGEN');
        $v = $this->owner->json('POST', '/api/v1/billing/cancel', ['confirm' => 'OPZEGGEN'])['data'];
        self::assertSame(['active', '2027-03-26 12:00:00.000'], [$v['status'], $v['delete_after']], 'Tot 26/12 schrijven, daarna 90 dagen bewaren');
        self::assertSame('canceled', $this->mollie->subscriptions[$sub]['status']);
        self::assertSame('HorecaPOS: abonnement opgezegd', end($this->mailer->sent)['subject']);
        self::assertContains('billing.cancelled', $this->auditActions($this->o['org']));

        $this->clock->advance(46 * 86400);
        $this->relogin();
        self::assertSame('cancelled', $this->billingStatus());
        $this->owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken']);
        self::assertSame(402, $this->owner->status());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_organizations')->fetchColumn(), 'Er wordt niets gewist');
    }

    public function testFreeOrganizationsNeverPayAndOnlyTheOwnerManagesBilling(): void
    {
        $this->appConfig = ['saas.mollie_api_key' => $this->mollie->apiKey];
        $o = $this->bootstrapOrganization(); // eerste installatie = gratis
        $owner = $this->login('eigenaar@example.test');
        self::assertSame('free', $owner->json('GET', '/api/v1/billing')['data']['status']);
        $owner->json('POST', '/api/v1/billing/start');
        self::assertSame(409, $owner->status());
        $this->clock->advance(400 * 86400);
        $owner = $this->login('eigenaar@example.test');
        $owner->json('POST', '/api/v1/catalog/categories', ['name' => 'Dranken']);
        self::assertSame(201, $owner->status(), 'Gratis: nooit geblokkeerd');
        $this->createUser($o['org'], $o['location'], 'manager', 'Mia', 'mia@example.test', '593712', true);
        $mia = $this->login('mia@example.test');
        $mia->json('GET', '/api/v1/billing');
        self::assertSame(403, $mia->status());
        self::assertSame([], $this->mollie->requests, 'Niets naar Mollie');
        self::assertNotEmpty(Uuid::v7());
    }

    public function testWebhooksOfRunningSubscriptionsFollowANewAddress(): void
    {
        $this->setUpClub();
        $this->owner->json('POST', '/api/v1/billing/start');
        $this->mollie->pay($this->mollie->lastPaymentId());
        $this->owner->json('GET', '/api/v1/billing');
        $sub = (string) array_key_first($this->mollie->subscriptions);
        self::assertSame('https://app.example.test/api/v1/webhooks/billing', $this->mollie->subscriptions[$sub]['webhookUrl']);

        // Verhuis: nieuw APP_URL → alle lopende abonnementen krijgen de nieuwe webhook.
        $this->appConfig['app.url'] = 'https://nieuw.example.test';
        $service = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Billing\SubscriptionService::class);
        self::assertSame(['updated' => 1, 'failed' => []], $service->refreshWebhooks());
        self::assertSame('https://nieuw.example.test/api/v1/webhooks/billing', $this->mollie->subscriptions[$sub]['webhookUrl']);

        $this->appConfig['app.url'] = 'http://onveilig.example.test';
        $this->expectException(\RuntimeException::class);
        $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(\App\Modules\Billing\SubscriptionService::class)->refreshWebhooks();
    }
}
