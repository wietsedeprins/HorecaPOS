<?php

declare(strict_types=1);

namespace App\Modules\Billing;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Modules\Audit\AuditLogger;
use App\Modules\Auth\EmailTokens;
use App\Services\Mail\MailQueue;
use App\Services\Mollie\MollieClient;
use App\Services\Mollie\MollieException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Abonnement per organisatie (Sprint 10, N5–N7): proef (15 dagen), daarna € 20/maand via Mollie.
 * De eerste betaling (Bancontact of kaart) geeft een domiciliëring; daarna een Mollie-abonnement
 * van één maand. De status wordt uit de datums berekend (geen cron nodig):
 *
 *  free       gratis (platformbeheer)                       → alles mag
 *  trial      proefperiode loopt                            → alles mag
 *  active     betaald tot paid_until                        → alles mag
 *  past_due   betaling uitgebleven, binnen 14 dagen respijt → alles mag, met melding
 *  read_only  respijt voorbij                               → alleen lezen (rapporten, archief, export)
 *  cancelled  opgezegd en de betaalde periode is voorbij    → alleen lezen, 90 dagen bewaard
 *  blocked    geblokkeerd door platformbeheer (misbruik)    → alleen lezen
 *
 * Er wordt nooit iets gewist zonder opzegging (N6).
 */
final class SubscriptionService
{
    public const WRITABLE = ['free', 'trial', 'active', 'past_due'];

    public function __construct(
        private Database $db,
        private Config $config,
        private ClockInterface $clock,
        private MollieClient $mollie,
        private MailQueue $mail,
        private EmailTokens $links,
        private AuditLogger $audit,
        private InvoiceService $invoices,
        private ?\App\Core\Logging\Logger $logger = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function row(int $org): array
    {
        $r = $this->db->query('SELECT * FROM POS_subscriptions WHERE organization_id = ?', [$org])->fetch();
        if ($r === false) {
            // Organisatie zonder rij (bv. van vóór de migratie zonder rij): proefperiode vanaf nu.
            $this->db->query('INSERT IGNORE INTO POS_subscriptions (organization_id, trial_ends_at, price_cents, location_price_cents) VALUES (?, ?, ?, ?)',
                [$org, SystemClock::toDb($this->now()->modify('+' . $this->trialDays() . ' days')), $this->price(), (int) $this->config->get('saas.location_price_cents', 1000)]);
            $r = $this->db->query('SELECT * FROM POS_subscriptions WHERE organization_id = ?', [$org])->fetch();
        }

        return (array) $r;
    }

    public function status(int $org): string
    {
        return $this->compute($this->row($org));
    }

    public function canWrite(int $org): bool
    {
        return in_array($this->status($org), self::WRITABLE, true);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    public function locationsView(int $org, ?array $r = null): array
    {
        $r ??= $this->row($org);
        $counts = $this->locationCounts($org);

        return ['active' => $counts['active'], 'qr' => $counts['qr'], 'price_cents' => (int) $r['location_price_cents'],
            'complimentary' => (bool) $r['locations_complimentary'] || (bool) $r['complimentary'], 'max' => $this->maxLocations($r)];
    }

    /** Huidig maandbedrag (voor een wijziging door platformbeheer). */
    public function monthlyNow(int $org): int
    {
        return $this->monthly($this->row($org));
    }

    /** @param array<string, mixed> $r */
    public function maxLocations(array $r): int
    {
        return $r['max_locations'] !== null ? (int) $r['max_locations'] : (int) $this->config->get('saas.max_locations', 10);
    }

    /** @return array<string, mixed> voor het scherm Abonnement */
    public function view(int $org): array
    {
        $r = $this->row($org);
        $status = $this->compute($r);
        $periodEnd = $this->periodEnd($r);

        return [
            'status' => $status,
            'can_write' => in_array($status, self::WRITABLE, true),
            'price_cents' => (int) $r['price_cents'],
            'monthly_cents' => $this->monthly($r),
            // Sprint 17: opbouw van de maandprijs en de vestigingen.
            'parts' => array_map(static fn (array $p): array => ['description' => $p['description'], 'amount_cents' => $p['amount_cents']], $this->parts($r)),
            'locations' => $this->locationsView($org, $r),
            'modules' => ['qr' => $this->qrModuleView($org), 'kiosk' => $this->kioskView($org, $r)],
            'trial_ends_at' => $r['trial_ends_at'],
            'paid_until' => $r['paid_until'],
            'grace_until' => $status === 'past_due' ? SystemClock::toDb($periodEnd->modify('+' . $this->graceDays() . ' days')) : null,
            'subscribed' => $r['mollie_subscription_id'] !== null && $r['cancelled_at'] === null,
            'cancelled_at' => $r['cancelled_at'],
            'delete_after' => $r['delete_after'],
            'next_payment' => $r['mollie_subscription_id'] !== null && $r['cancelled_at'] === null && $r['blocked_at'] === null
                ? ['date' => SystemClock::toDb($periodEnd), 'amount_cents' => $this->monthly($r)] : null,
            'invoicing' => $this->invoices->enabled(),
            'configured' => $this->apiKey() !== '',
            'test_mode' => str_starts_with($this->apiKey(), 'test_'),
            'payments' => array_map(static fn (array $p): array => [
                'id' => $p['mollie_payment_id'], 'type' => $p['sequence_type'], 'status' => $p['status'], 'amount_cents' => (int) $p['amount_cents'],
                'paid_at' => $p['paid_at'], 'created_at' => $p['created_at'],
            ], $this->db->query('SELECT * FROM POS_billing_payments WHERE organization_id = ? ORDER BY id DESC LIMIT 24', [$org])->fetchAll()),
        ];
    }

    /**
     * Abonnement starten: Mollie-klant (één keer) en een eerste betaling. Geeft de link naar de
     * betaalpagina van Mollie (Bancontact of kaart). Na betaling volgt de domiciliëring.
     *
     * @return array{checkout_url: string}
     */
    public function start(int $org, int $userId): array
    {
        $r = $this->row($org);
        if ((bool) $r['complimentary']) {
            throw HttpException::conflict('complimentary', 'Deze vereniging gebruikt HorecaPOS gratis; er is geen abonnement nodig.');
        }
        if ($r['blocked_at'] !== null) {
            throw HttpException::conflict('blocked', 'Deze vereniging is geblokkeerd. Neem contact op.');
        }
        if ($r['mollie_subscription_id'] !== null && $r['cancelled_at'] === null) {
            throw HttpException::conflict('already_subscribed', 'Het abonnement loopt al.');
        }
        $o = $this->db->query(
            "SELECT o.name, u.email FROM POS_organizations o JOIN POS_users u ON u.organization_id = o.id
               JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id
               JOIN POS_role_permissions rp ON rp.role_id = ulr.role_id AND rp.permission = 'organization.manage'
              WHERE o.id = ? AND u.status = 'active' AND u.email IS NOT NULL ORDER BY u.id LIMIT 1",
            [$org],
        )->fetch();
        try {
            $customer = $r['mollie_customer_id'];
            if ($customer === null) {
                $c = $this->call('POST', 'customers', ['name' => (string) ($o['name'] ?? 'Vereniging ' . $org), 'email' => (string) ($o['email'] ?? ''), 'metadata' => ['organization_id' => $org]]);
                $customer = (string) $c['id'];
                $this->db->query('UPDATE POS_subscriptions SET mollie_customer_id = ? WHERE organization_id = ?', [$customer, $org]);
            }
            $body = [
                'amount' => MollieClient::amount($this->monthly($r)),
                'description' => 'HorecaPOS abonnement ' . ($o['name'] ?? ''),
                'customerId' => $customer,
                'sequenceType' => 'first',
                'redirectUrl' => $this->links->link('/beheer?abonnement=terug'),
                'metadata' => ['organization_id' => $org, 'kind' => 'first'],
            ];
            if (($hook = $this->webhookUrl()) !== null) {
                $body['webhookUrl'] = $hook;
            }
            $p = $this->call('POST', 'payments', $body, 'sub-first-' . $org . '-' . bin2hex(random_bytes(6)));
        } catch (MollieException $e) {
            throw new HttpException(502, $e->errorCode(), $e->getMessage());
        }
        $this->recordPayment($org, $p);
        $this->audit->record($org, 'billing.checkout_started', null, $userId, null, 'organization', $org, ['payment' => $p['id']]);
        $url = (string) ($p['_links']['checkout']['href'] ?? '');
        if (!str_starts_with($url, 'https://')) {
            throw new HttpException(502, 'mollie_error', 'Mollie gaf geen betaalpagina terug.');
        }

        return ['checkout_url' => $url];
    }

    /** Na terugkeer van de betaalpagina of bij het openen van het scherm: open betalingen bijwerken. */
    public function refreshOpen(int $org): void
    {
        foreach ($this->db->query("SELECT mollie_payment_id FROM POS_billing_payments WHERE organization_id = ? AND status IN ('open', 'pending', 'authorized') ORDER BY id DESC LIMIT 3", [$org])->fetchAll(\PDO::FETCH_COLUMN) as $id) {
            try {
                $this->handlePayment((string) $id);
            } catch (MollieException) {
                // volgende keer opnieuw
            }
        }
    }

    /**
     * Webhook of terugkeer: de status van een Mollie-betaling opnieuw opvragen (de inhoud van een
     * webhook wordt niet vertrouwd) en het abonnement bijwerken.
     */
    public function handlePayment(string $paymentId): void
    {
        if (!preg_match('/^tr_[A-Za-z0-9]{4,40}$/', $paymentId)) {
            return;
        }
        $p = $this->call('GET', 'payments/' . $paymentId);
        $org = $this->db->query('SELECT organization_id FROM POS_billing_payments WHERE mollie_payment_id = ?', [$paymentId])->fetchColumn();
        if ($org === false && isset($p['customerId'])) {
            // Nieuwe maandbetaling van Mollie: organisatie via de klant.
            $org = $this->db->query('SELECT organization_id FROM POS_subscriptions WHERE mollie_customer_id = ?', [(string) $p['customerId']])->fetchColumn();
        }
        if ($org === false) {
            return;
        }
        $org = (int) $org;
        $before = $this->db->query('SELECT status FROM POS_billing_payments WHERE mollie_payment_id = ?', [$paymentId])->fetchColumn();
        $this->recordPayment($org, $p);
        $status = (string) ($p['status'] ?? 'open');
        if ($before === $status) {
            return; // niets nieuws (webhook twee keer)
        }
        $sub = $this->row($org);
        if ($status === 'paid') {
            [$from, $until] = $this->db->transaction(function () use ($org, $p, $sub): array {
                // Een maand telt vanaf de vervaldag (einde proef of betaalde periode); na een lange onderbreking vanaf nu.
                $from = $this->periodEnd($sub);
                if ($from < $this->now()->modify('-' . $this->graceDays() . ' days')) {
                    $from = $this->now();
                }
                $until = $from->modify('+1 month');
                $this->db->query('UPDATE POS_subscriptions SET paid_until = ?, payment_failed_at = NULL, cancelled_at = NULL, delete_after = NULL WHERE organization_id = ?',
                    [SystemClock::toDb($until), $org]);
                if (($p['sequenceType'] ?? '') === 'first') {
                    $this->createMollieSubscription($org, (string) $p['customerId'], $p['mandateId'] ?? null, $until);
                }
                $this->audit->record($org, 'billing.paid', null, null, null, 'organization', $org, ['payment' => $p['id'], 'paid_until' => SystemClock::toDb($until)]);

                return [$from, $until];
            });
            // Factuur (Sprint 11) na de betaling: een fout hier maakt de betaling niet ongedaan.
            try {
                $this->invoices->forPayment($org, (string) $p['id'], MollieClient::cents($p['amount'] ?? null), $from, $until, $this->invoiceParts($org, MollieClient::cents($p['amount'] ?? null)));
            } catch (\Throwable $e) {
                $this->logger?->error('Factuur niet aangemaakt', ['organization_id' => $org, 'payment' => (string) $p['id'], 'error' => $e::class]);
            }
        } elseif (in_array($status, ['failed', 'expired', 'canceled'], true)) {
            if (($p['sequenceType'] ?? '') === 'recurring') {
                $this->db->query('UPDATE POS_subscriptions SET payment_failed_at = ? WHERE organization_id = ?', [SystemClock::toDb($this->now()), $org]);
                $this->notifyOwner($org, 'HorecaPOS: betaling mislukt',
                    "De maandelijkse betaling van je HorecaPOS-abonnement is niet gelukt.\n\nJe kunt HorecaPOS nog " . $this->graceDays()
                    . " dagen gewoon gebruiken. Kijk in Beheer → Instellingen → Abonnement om opnieuw te betalen:\n" . $this->links->link('/beheer') . "\n");
            }
            $this->audit->record($org, 'billing.payment_' . $status, null, null, null, 'organization', $org, ['payment' => $p['id']]);
        }
    }

    /**
     * Na een verhuis naar een ander adres (Sprint 11, P4): de webhook van elk lopend Mollie-abonnement
     * naar het huidige APP_URL zetten, anders meldt Mollie de maandbetalingen nog aan het oude adres.
     *
     * @return array{updated: int, failed: list<int>} failed = organisaties waar het niet lukte
     */
    public function refreshWebhooks(): array
    {
        $url = $this->webhookUrl();
        if ($url === null) {
            throw new \RuntimeException('APP_URL moet met https:// beginnen.');
        }
        $updated = 0;
        $failed = [];
        foreach ($this->db->query('SELECT organization_id, mollie_customer_id, mollie_subscription_id FROM POS_subscriptions
            WHERE mollie_subscription_id IS NOT NULL AND mollie_customer_id IS NOT NULL AND cancelled_at IS NULL')->fetchAll() as $r) {
            try {
                $this->call('PATCH', 'customers/' . $r['mollie_customer_id'] . '/subscriptions/' . $r['mollie_subscription_id'], ['webhookUrl' => $url]);
                $updated++;
            } catch (MollieException) {
                $failed[] = (int) $r['organization_id'];
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }

    /** Opzeggen: geen nieuwe betalingen; schrijven tot het einde van de betaalde periode, daarna 90 dagen alleen lezen. */
    public function cancel(int $org, int $userId): void
    {
        $r = $this->row($org);
        if ($r['cancelled_at'] !== null) {
            return;
        }
        if ($r['mollie_subscription_id'] !== null && $r['mollie_customer_id'] !== null) {
            try {
                $this->call('DELETE', 'customers/' . $r['mollie_customer_id'] . '/subscriptions/' . $r['mollie_subscription_id']);
            } catch (MollieException $e) {
                if ($e->httpStatus() !== 404) {
                    throw new HttpException(502, $e->errorCode(), $e->getMessage());
                }
            }
        }
        $end = $this->periodEnd($r);
        $deleteAfter = max($end, $this->now())->modify('+' . (int) $this->config->get('saas.retention_days', 90) . ' days');
        $this->db->query('UPDATE POS_subscriptions SET cancelled_at = ?, delete_after = ?, mollie_subscription_id = NULL WHERE organization_id = ?',
            [SystemClock::toDb($this->now()), SystemClock::toDb($deleteAfter), $org]);
        $this->audit->record($org, 'billing.cancelled', null, $userId, null, 'organization', $org, ['delete_after' => SystemClock::toDb($deleteAfter)]);
        $this->notifyOwner($org, 'HorecaPOS: abonnement opgezegd',
            "Je abonnement is opgezegd. Je kunt HorecaPOS gebruiken tot " . $end->format('d/m/Y') . ". Daarna kun je nog "
            . (int) $this->config->get('saas.retention_days', 90) . " dagen je gegevens bekijken en exporteren; daarna worden ze verwijderd.\n\n"
            . "Bedacht? In Beheer → Instellingen → Abonnement kun je opnieuw starten.\n");
    }

    /** Platformbeheer: gratis aan/uit, proef verlengen, blokkeren. */
    public function adminUpdate(int $org, array $changes): void
    {
        $this->row($org);
        foreach ($changes as $col => $value) {
            if (!in_array($col, ['complimentary', 'trial_ends_at', 'blocked_at', 'blocked_reason', 'price_cents', 'module_qr_complimentary', 'module_qr_price_cents', 'location_price_cents', 'locations_complimentary', 'max_locations', 'module_kiosk_price_cents', 'module_kiosk_complimentary'], true)) {
                throw new \InvalidArgumentException($col);
            }
            $this->db->query("UPDATE POS_subscriptions SET $col = ? WHERE organization_id = ?", [$value, $org]);
        }
    }

    // ---------------------------------------------------------------- Sprint 14: module QR-bestellen

    /**
     * Mag deze organisatie QR-bestellen gebruiken? Gratis (platformbeheer), tijdens de proef, of
     * met de module in een lopend abonnement (na opzeggen van de module tot het einde van de maand).
     */
    public function qrModuleActive(int $org): bool
    {
        $r = $this->row($org);
        $status = $this->compute($r);
        if (!in_array($status, self::WRITABLE, true)) {
            return false;
        }
        if ((bool) $r['module_qr_complimentary'] || $status === 'trial' || (bool) $r['module_qr']) {
            return true;
        }

        return $r['module_qr_until'] !== null && $this->now() < new DateTimeImmutable((string) $r['module_qr_until'], new DateTimeZone('UTC'));
    }

    /** @return array<string, mixed> */
    public function qrModuleView(int $org): array
    {
        $r = $this->row($org);

        return [
            'active' => $this->qrModuleActive($org),
            'subscribed' => (bool) $r['module_qr'],
            'complimentary' => (bool) $r['module_qr_complimentary'],
            'in_trial' => $this->compute($r) === 'trial',
            'until' => $r['module_qr_until'],
            'price_cents' => (int) $r['module_qr_price_cents'],
        ];
    }

    /**
     * Module QR-bestellen nemen of opzeggen (de eigenaar). Loopt er een Mollie-abonnement, dan wordt
     * het maandbedrag aangepast vanaf de volgende betaling. Opzeggen: bruikbaar tot het einde van de
     * betaalde periode.
     */
    public function setQrModule(int $org, int $userId, bool $on): array
    {
        $r = $this->row($org);
        if ((bool) $r['module_qr_complimentary']) {
            throw HttpException::conflict('complimentary', 'De module QR-bestellen is voor deze vereniging gratis.');
        }
        if ((bool) $r['module_qr'] === $on) {
            return $this->qrModuleView($org);
        }
        $until = $on ? null : SystemClock::toDb(max($this->periodEnd($r), $this->now()));
        $after = $r;
        $after['module_qr'] = $on ? 1 : 0;
        if ($r['mollie_subscription_id'] !== null && $r['mollie_customer_id'] !== null && $r['cancelled_at'] === null) {
            try {
                $this->call('PATCH', 'customers/' . $r['mollie_customer_id'] . '/subscriptions/' . $r['mollie_subscription_id'],
                    ['amount' => MollieClient::amount($this->monthly($after)), 'description' => 'HorecaPOS abonnement (vereniging ' . $org . ')' . ($on ? ' + QR-bestellen' : '')]);
            } catch (MollieException $e) {
                throw new HttpException(502, $e->errorCode(), $e->getMessage());
            }
        }
        $this->db->query('UPDATE POS_subscriptions SET module_qr = ?, module_qr_until = ? WHERE organization_id = ?', [(int) $on, $until, $org]);
        $this->audit->record($org, $on ? 'billing.module_qr_on' : 'billing.module_qr_off', null, $userId, null, 'organization', $org, ['monthly_cents' => $this->monthly($after)]);

        return $this->qrModuleView($org);
    }

    /** Maandbedrag: abonnement + extra vestigingen + genomen modules (gratis telt niet). @param array<string, mixed> $r */
    private function monthly(array $r, ?array $counts = null): int
    {
        return array_sum(array_column($this->parts($r, $counts), 'amount_cents'));
    }

    /**
     * Sprint 17: aantal actieve vestigingen en vestigingen met QR-bestellen aan. Sprint 25: en het
     * aantal kiosken (niet verwijderd; ook een ingetrokken kiosk telt tot ze verwijderd is).
     *
     * @return array{active: int, qr: int, kiosk: int}
     */
    public function locationCounts(int $org): array
    {
        $r = $this->db->query("SELECT COUNT(*) AS active, COALESCE(SUM(qr_ordering_enabled), 0) AS qr FROM POS_locations WHERE organization_id = ? AND status = 'active'", [$org])->fetch();

        return ['active' => (int) ($r['active'] ?? 0), 'qr' => (int) ($r['qr'] ?? 0), 'kiosk' => $this->kioskCount($org)];
    }

    // ---------------------------------------------------------------- Sprint 25: module Kiosk

    /** Kiosken die aangerekend worden: elk kiosktoestel dat niet verwijderd is. */
    public function kioskCount(int $org): int
    {
        return (int) $this->db->query("SELECT COUNT(*) FROM POS_devices d JOIN POS_locations l ON l.organization_id = d.organization_id AND l.id = d.location_id AND l.status = 'active'
                                        WHERE d.organization_id = ? AND d.type = 'kiosk' AND d.archived_at IS NULL", [$org])->fetchColumn();
    }

    /** @param array<string, mixed>|null $r @return array{count: int, price_cents: int, complimentary: bool, quote_add: array<string, mixed>} */
    public function kioskView(int $org, ?array $r = null): array
    {
        $r ??= $this->row($org);
        $counts = $this->locationCounts($org);

        return [
            'count' => $counts['kiosk'],
            'price_cents' => (int) $r['module_kiosk_price_cents'],
            'complimentary' => (bool) $r['module_kiosk_complimentary'] || (bool) $r['complimentary'],
            'quote_add' => ['before_cents' => $this->monthly($r, $counts), 'after_cents' => $this->monthly($r, ['kiosk' => $counts['kiosk'] + 1] + $counts), 'free' => $this->compute($r) === 'free'],
        ];
    }

    /** Mag de kiosk bestellingen aannemen? Zelfde regel als de kassa: proef, actief of gratis. */
    public function kioskActive(int $org): bool
    {
        return $this->canWrite($org);
    }

    /**
     * De opbouw van de maandprijs (ook voor de factuur): abonnement (eerste vestiging), extra
     * vestigingen (Sprint 17) en de QR-module per vestiging met QR-bestellen (minstens één).
     *
     * @param array<string, mixed> $r
     * @param array{active: int, qr: int, kiosk?: int}|null $counts null = de huidige
     * @return list<array{description: string, amount_cents: int, quantity: int}>
     */
    private function parts(array $r, ?array $counts = null): array
    {
        $counts ??= $this->locationCounts((int) $r['organization_id']);
        $parts = [['description' => 'Abonnement HorecaPOS', 'amount_cents' => (int) $r['price_cents'], 'quantity' => 1]];
        $extra = max(0, $counts['active'] - 1);
        if ($extra > 0 && !(bool) ($r['locations_complimentary'] ?? false) && (int) ($r['location_price_cents'] ?? 0) > 0) {
            $parts[] = ['description' => 'Extra vestiging' . ($extra > 1 ? ' × ' . $extra : ''), 'amount_cents' => $extra * (int) $r['location_price_cents'], 'quantity' => $extra];
        }
        if ((bool) ($r['module_qr'] ?? false) && !(bool) ($r['module_qr_complimentary'] ?? false) && (int) ($r['module_qr_price_cents'] ?? 0) > 0) {
            $n = max(1, $counts['qr']);
            $parts[] = ['description' => 'Module QR-bestellen' . ($n > 1 ? ' × ' . $n . ' vestigingen' : ''), 'amount_cents' => $n * (int) $r['module_qr_price_cents'], 'quantity' => $n];
        }
        // Sprint 25: per kiosk per maand.
        $kiosks = $counts['kiosk'] ?? $this->kioskCount((int) $r['organization_id']);
        if ($kiosks > 0 && !(bool) ($r['module_kiosk_complimentary'] ?? false) && (int) ($r['module_kiosk_price_cents'] ?? 0) > 0) {
            $parts[] = ['description' => 'Module Kiosk' . ($kiosks > 1 ? ' × ' . $kiosks . ' kiosken' : ''), 'amount_cents' => $kiosks * (int) $r['module_kiosk_price_cents'], 'quantity' => $kiosks];
        }

        return $parts;
    }

    /**
     * Onderdelen voor de factuur (één regel per onderdeel).
     *
     * @return list<array{description: string, amount_cents: int}>
     */
    private function invoiceParts(int $org, int $total): array
    {
        $parts = array_map(static fn (array $p): array => ['description' => $p['description'], 'amount_cents' => $p['amount_cents']], $this->parts($this->row($org)));
        if (array_sum(array_column($parts, 'amount_cents')) !== $total) {
            return [['description' => 'Abonnement HorecaPOS', 'amount_cents' => $total]]; // bedrag gewijzigd sinds de betaling: één regel
        }

        return $parts;
    }

    /**
     * Sprint 17: de maandprijs is veranderd (vestiging erbij of gesloten, QR aan of uit in een
     * vestiging). Het lopende Mollie-abonnement krijgt het nieuwe bedrag: dat geldt vanaf de
     * volgende betaling, zonder pro rata. De eigenaar krijgt een e-mail.
     *
     * @param array{active: int, qr: int, kiosk?: int}|null $before aantallen vóór de wijziging
     */
    public function priceChanged(int $org, ?int $userId, string $reason, ?array $before, ?int $oldCents = null): void
    {
        $r = $this->row($org);
        $old = $oldCents ?? $this->monthly($r, $before);
        $new = $this->monthly($r);
        if ($old === $new) {
            return;
        }
        if ($r['mollie_subscription_id'] !== null && $r['mollie_customer_id'] !== null && $r['cancelled_at'] === null) {
            try {
                $this->call('PATCH', 'customers/' . $r['mollie_customer_id'] . '/subscriptions/' . $r['mollie_subscription_id'],
                    ['amount' => MollieClient::amount($new), 'description' => 'HorecaPOS abonnement (vereniging ' . $org . ')']);
            } catch (MollieException $e) {
                // De wijziging zelf gaat door; platformbeheer ziet het in het logboek en de audit-log.
                $this->logger?->error('Mollie-abonnement niet bijgewerkt', ['organization_id' => $org, 'error' => $e->errorCode()]);
            }
        }
        $this->audit->record($org, 'billing.price_changed', null, $userId, null, 'organization', $org, ['reason' => $reason, 'before_cents' => $old, 'after_cents' => $new]);
        if ($this->compute($r) !== 'free') {
            $eur = static fn (int $c): string => '€ ' . number_format($c / 100, 2, ',', '.');
            $this->notifyOwner($org, 'HorecaPOS: nieuwe maandprijs ' . $eur($new),
                "Je abonnement is gewijzigd ($reason).\n\nNieuwe maandprijs: " . $eur($new) . ' (was ' . $eur($old) . ").\n"
                . "Dat geldt vanaf de volgende maandelijkse betaling; de lopende maand blijft zoals ze is.\n\n"
                . implode("\n", array_map(static fn (array $p): string => '- ' . $p['description'] . ': ' . $eur($p['amount_cents']), $this->parts($r))) . "\n");
        }
    }

    /**
     * Sprint 17: wat kost het na een wijziging (om vooraf te tonen)?
     *
     * @param array{active: int, qr: int, kiosk?: int} $after
     * @return array{before_cents: int, after_cents: int, free: bool}
     */
    public function quote(int $org, array $after): array
    {
        $r = $this->row($org);

        return ['before_cents' => $this->monthly($r), 'after_cents' => $this->monthly($r, $after), 'free' => $this->compute($r) === 'free'];
    }

    /** @param array<string, mixed> $r */
    private function compute(array $r): string
    {
        $now = $this->now();
        if ($r['blocked_at'] !== null) {
            return 'blocked';
        }
        if ((bool) $r['complimentary']) {
            return 'free';
        }
        $end = $this->periodEnd($r);
        if ($r['cancelled_at'] !== null) {
            return $now < $end ? 'active' : 'cancelled';
        }
        if ($now < new DateTimeImmutable((string) $r['trial_ends_at'], new DateTimeZone('UTC')) && ($r['paid_until'] === null || $now >= new DateTimeImmutable((string) $r['paid_until'], new DateTimeZone('UTC')))) {
            return 'trial';
        }
        if ($now < $end) {
            return 'active';
        }

        return $now < $end->modify('+' . $this->graceDays() . ' days') ? 'past_due' : 'read_only';
    }

    /** Einde van de proef of van de betaalde periode, wat het laatst is. @param array<string, mixed> $r */
    private function periodEnd(array $r): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $trial = new DateTimeImmutable((string) $r['trial_ends_at'], $utc);

        return $r['paid_until'] !== null ? max($trial, new DateTimeImmutable((string) $r['paid_until'], $utc)) : $trial;
    }

    private function createMollieSubscription(int $org, string $customer, ?string $mandate, DateTimeImmutable $start): void
    {
        $r = $this->row($org);
        $body = [
            'amount' => MollieClient::amount($this->monthly($r)),
            'interval' => '1 month',
            'startDate' => $start->format('Y-m-d'),
            'description' => 'HorecaPOS abonnement (vereniging ' . $org . ')',
            'metadata' => ['organization_id' => $org],
        ];
        if ($mandate !== null) {
            $body['mandateId'] = $mandate;
        }
        if (($hook = $this->webhookUrl()) !== null) {
            $body['webhookUrl'] = $hook;
        }
        $s = $this->call('POST', 'customers/' . $customer . '/subscriptions', $body, 'sub-create-' . $org . '-' . $start->format('Ymd'));
        $this->db->query('UPDATE POS_subscriptions SET mollie_subscription_id = ?, mollie_mandate_id = ? WHERE organization_id = ?', [(string) $s['id'], $mandate, $org]);
    }

    /** @param array<string, mixed> $p */
    private function recordPayment(int $org, array $p): void
    {
        $now = SystemClock::toDb($this->now());
        $status = in_array($p['status'] ?? '', ['open', 'pending', 'authorized', 'paid', 'failed', 'canceled', 'expired'], true) ? (string) $p['status'] : 'open';
        $this->db->query(
            'INSERT INTO POS_billing_payments (organization_id, mollie_payment_id, sequence_type, status, amount_cents, paid_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), paid_at = COALESCE(paid_at, VALUES(paid_at)), updated_at = VALUES(updated_at)',
            [$org, (string) $p['id'], ($p['sequenceType'] ?? '') === 'recurring' ? 'recurring' : 'first', $status, MollieClient::cents($p['amount'] ?? null),
                $status === 'paid' ? $now : null, $now, $now],
        );
    }

    public function notifyOwner(int $org, string $subject, string $body): void
    {
        foreach ($this->db->query(
            "SELECT DISTINCT u.email FROM POS_users u JOIN POS_user_location_roles ulr ON ulr.organization_id = u.organization_id AND ulr.user_id = u.id
               JOIN POS_role_permissions rp ON rp.role_id = ulr.role_id AND rp.permission = 'organization.manage'
              WHERE u.organization_id = ? AND u.status = 'active' AND u.email IS NOT NULL",
            [$org],
        )->fetchAll(\PDO::FETCH_COLUMN) as $email) {
            $this->mail->enqueue($org, (string) $email, $subject, $body);
        }
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function call(string $method, string $path, ?array $body = null, ?string $idempotency = null): array
    {
        if ($this->apiKey() === '') {
            throw new MollieException('mollie_not_configured', 'Abonnementen zijn nog niet ingesteld (MOLLIE_PLATFORM_API_KEY).');
        }

        return $this->mollie->call($this->apiKey(), $method, $path, $body, $idempotency, (string) $this->config->get('payments.mollie_base_url', MollieClient::BASE_URL));
    }

    private function webhookUrl(): ?string
    {
        $url = $this->links->link('/api/v1/webhooks/billing');

        return str_starts_with($url, 'https://') ? $url : null;
    }

    private function apiKey(): string
    {
        return (string) $this->config->get('saas.mollie_api_key', '');
    }

    private function trialDays(): int
    {
        return (int) $this->config->get('saas.trial_days', 15);
    }

    private function graceDays(): int
    {
        return (int) $this->config->get('saas.grace_days', 14);
    }

    private function price(): int
    {
        return (int) $this->config->get('saas.price_cents', 2000);
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }
}
