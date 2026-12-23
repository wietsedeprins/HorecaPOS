<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

use App\Core\Clock\ClockInterface;
use App\Core\Clock\SystemClock;
use App\Core\Config;
use App\Core\Database\Database;
use App\Core\Http\HttpException;
use App\Core\Http\Input;
use App\Core\Http\ValidationException;
use App\Core\Uuid;
use App\Modules\Access\Permission;
use App\Modules\Audit\AuditLogger;
use App\Services\Mollie\MollieClient;
use App\Services\Http\HttpTransport;
use App\Services\Security\SecretBox;
use App\Services\Security\TokenGenerator;
use PDOException;

/**
 * Betaalterminal (Sprint 7, H1–H12): betaling starten op de terminal, status opvolgen (kassa vraagt
 * elke 2 s; webhook als extra), annuleren, en de geslaagde betaling in dezelfde transactie als het
 * ticket koppelen. Een betaling die lukte maar aan geen ticket hangt, blijft zichtbaar (H7).
 */
final class TerminalService
{
    private const PURPOSE_API_KEY = 'payments.sumup.api_key';
    private const PURPOSE_AFFILIATE = 'payments.sumup.affiliate_key';
    private const PURPOSE_MOLLIE = 'payments.mollie.api_key';
    private const PURPOSE_WEBHOOK = 'payments.webhook_token';
    private const MAX_CENTS = 10_000_000;
    /** Na zoveel seconden zonder resultaat: de terminal laten stoppen. */
    private const TERMINATE_AFTER = 240;
    /** Na zoveel seconden: "verlopen" (blijft opnieuw te controleren). */
    private const EXPIRE_AFTER = 600;

    public function __construct(
        private TerminalRepository $repo,
        private Database $db,
        private ClockInterface $clock,
        private SecretBox $secrets,
        private HttpTransport $http,
        private Config $config,
        private AuditLogger $audit,
    ) {
    }

    // ================================================================ beheer

    /** @return array<string, mixed> instellingen, terminals, toestellen en betalingen van een vestiging */
    public function settings(int $org, int $locationId): array
    {
        $p = $this->repo->activeProvider($org);
        $terminals = $this->repo->terminals($org, $locationId);
        $mollie = $this->repo->providerByType($org, 'mollie');

        return [
            // Sprint 26: QR-betaling op de kiosk (Mollie, ook naast SumUp; de oefenterminal oefent mee).
            'qr' => [
                'available' => $this->qrProvider($org) !== null,
                'mollie_key_set' => $mollie !== null && $mollie['api_key_encrypted'] !== null,
                'simulator' => $p !== null && $p['provider'] === 'simulator',
            ],
            'provider' => $p === null ? null : [
                'type' => $p['provider'],
                'merchant_code' => $p['merchant_code'],
                'api_key_set' => $p['api_key_encrypted'] !== null,
                'affiliate_app_id' => $p['affiliate_app_id'],
                'affiliate_key_set' => $p['affiliate_key_encrypted'] !== null,
                'webhook' => $this->webhookUrl($p) !== null,
            ],
            'terminals' => array_map(fn (array $t): array => $this->terminalView($t), $terminals),
            'devices' => $this->repo->posDevices($org, $locationId),
            'unattached' => array_map(fn (array $x): array => $this->paymentView($x), $this->repo->unattached($org, $locationId)),
            'recent' => array_map(fn (array $x): array => $this->paymentView($x) + [
                'terminal_name' => $x['terminal_name'], 'user_name' => $x['user_name'], 'ticket_number' => $x['ticket_number'],
            ], $this->repo->recent($org, $locationId)),
        ];
    }

    /** @param array<string, mixed> $data type (sumup|simulator), merchant_code, api_key, affiliate_app_id, affiliate_key */
    public function saveProvider(int $org, int $userId, array $data): void
    {
        $in = new Input($data);
        $type = $in->oneOf('type', ['mollie', 'sumup', 'simulator'], true);
        $merchant = $in->string('merchant_code', $type === 'sumup', 32, 3);
        $apiKey = $in->secret('api_key', false, 200);
        $apiKey = $apiKey !== null ? trim($apiKey) : null;
        $appId = $in->string('affiliate_app_id', false, 100);
        $affKey = $in->secret('affiliate_key', false, 200);
        $affKey = $affKey !== null ? trim($affKey) : null;
        $in->validate();
        if ($merchant !== null && !preg_match('/^[A-Za-z0-9]{3,32}$/', $merchant)) {
            throw ValidationException::field('merchant_code', 'De merchant code bestaat uit letters en cijfers (zie je SumUp-profiel).');
        }
        $existing = $this->repo->providerByType($org, (string) $type);
        if ($type === 'sumup' && ($apiKey === null || $apiKey === '') && ($existing === null || $existing['api_key_encrypted'] === null)) {
            throw ValidationException::field('api_key', 'Geef de API-sleutel van SumUp.');
        }
        $fields = [];
        if ($type === 'mollie') {
            // N13: Mollie-terminal. Alleen de API-sleutel (test_… of live_…), versleuteld bewaard.
            if (($apiKey === null || $apiKey === '') && ($existing === null || $existing['api_key_encrypted'] === null)) {
                throw ValidationException::field('api_key', 'Geef de API-sleutel van Mollie (begint met test_ of live_).');
            }
            if ($apiKey !== null && $apiKey !== '') {
                if (!preg_match('/^(test|live)_[A-Za-z0-9]{20,}$/', $apiKey)) {
                    throw ValidationException::field('api_key', 'Een Mollie-sleutel begint met test_ of live_ (Mollie → Ontwikkelaars → API-sleutels).');
                }
                $fields['api_key_encrypted'] = $this->secrets->encrypt($apiKey, self::PURPOSE_MOLLIE);
            }
        }
        if ($type === 'sumup') {
            $fields['merchant_code'] = strtoupper((string) $merchant);
            $fields['affiliate_app_id'] = $appId !== '' ? $appId : null;
            if ($apiKey !== null && $apiKey !== '') {
                $fields['api_key_encrypted'] = $this->secrets->encrypt($apiKey, self::PURPOSE_API_KEY);
            }
            if ($affKey !== null && $affKey !== '') {
                $fields['affiliate_key_encrypted'] = $this->secrets->encrypt($affKey, self::PURPOSE_AFFILIATE);
            }
        }
        $this->db->transaction(function () use ($org, $type, $existing, $fields): void {
            if ($existing === null) {
                $token = (new TokenGenerator())->token();
                $id = $this->repo->insertProvider($org, (string) $type, $fields + [
                    'webhook_token_hash' => hash('sha256', $token),
                    'webhook_token_encrypted' => $this->secrets->encrypt($token, self::PURPOSE_WEBHOOK),
                ]);
            } else {
                $id = $existing['id'];
                $this->repo->updateProvider($org, $id, $fields + ['is_active' => 1]);
            }
            $this->repo->activateOnly($org, $id);
        });
        // Geen geheimen in de audit-log, alleen wat er veranderde.
        $this->audit->record($org, 'terminal.provider_saved', null, $userId, null, 'payment_provider', null, [
            'type' => $type, 'merchant_code' => $fields['merchant_code'] ?? null, 'api_key_changed' => isset($fields['api_key_encrypted']),
        ]);
    }

    /**
     * Sprint 26: Mollie-sleutel voor de QR-betaling op de kiosk, zonder de actieve aanbieder van de
     * terminals te wijzigen (bv. SumUp-terminal + Mollie voor QR). Is Mollie al de aanbieder, dan is
     * het dezelfde sleutel.
     */
    public function saveQrKey(int $org, int $userId, array $data): void
    {
        $in = new Input($data);
        $apiKey = $in->secret('api_key', true, 200);
        $in->validate();
        $apiKey = trim((string) $apiKey);
        if (!preg_match('/^(test|live)_[A-Za-z0-9]{20,}$/', $apiKey)) {
            throw ValidationException::field('api_key', 'Een Mollie-sleutel begint met test_ of live_ (Mollie → Ontwikkelaars → API-sleutels).');
        }
        $encrypted = $this->secrets->encrypt($apiKey, self::PURPOSE_MOLLIE);
        $this->db->transaction(function () use ($org, $encrypted): void {
            $existing = $this->repo->providerByType($org, 'mollie');
            if ($existing !== null) {
                $this->repo->updateProvider($org, $existing['id'], ['api_key_encrypted' => $encrypted]);

                return;
            }
            $token = (new TokenGenerator())->token();
            $active = $this->repo->activeProvider($org);
            $this->repo->insertProvider($org, 'mollie', [
                'api_key_encrypted' => $encrypted,
                'webhook_token_hash' => hash('sha256', $token),
                'webhook_token_encrypted' => $this->secrets->encrypt($token, self::PURPOSE_WEBHOOK),
                'is_active' => $active === null ? 1 : 0,
            ]);
        });
        $this->audit->record($org, 'terminal.qr_key_saved', null, $userId, null, 'payment_provider', null, ['api_key_changed' => true]);
    }

    /** Kan deze organisatie met een QR-code laten betalen? (Mollie-sleutel, of de oefenterminal) */
    public function qrAvailable(int $org): bool
    {
        return $this->qrProvider($org) !== null;
    }

    /** @return array{readers: int, available: list<array{external_id: string, name: string, status: string}>} test de verbinding en werkt de koppelstatus bij */
    public function testConnection(int $org): array
    {
        [$provider, $impl, $config] = $this->provider($org);
        try {
            $readers = $impl->readers($config);
        } catch (ProviderException $e) {
            throw self::http($e);
        }
        foreach ($readers as $r) {
            $this->db->query('UPDATE POS_payment_terminals SET status = ? WHERE provider_id = ? AND external_id = ?', [$r['status'], $provider['id'], $r['external_id']]);
        }

        return ['readers' => count($readers), 'available' => $readers];
    }

    /** @return array<string, mixed> de nieuwe terminal */
    public function pair(int $org, int $userId, int $locationId, string $code, string $name): array
    {
        [$provider, $impl, $config] = $this->provider($org);
        $code = trim($code);
        if ($provider['provider'] === 'mollie') {
            if (!preg_match('/^term_[A-Za-z0-9]{4,40}$/', $code)) {
                throw ValidationException::field('pairing_code', 'Kies de Mollie-terminal uit de lijst (een id die begint met term_).');
            }
        } else {
            $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');
        }
        if ($provider['provider'] === 'sumup' && !preg_match('/^[A-Z0-9]{8,9}$/', $code)) {
            throw ValidationException::field('pairing_code', 'De koppelcode op de Solo heeft 8 of 9 letters en cijfers.');
        }
        try {
            $reader = $impl->pair($config, $code, $name);
        } catch (ProviderException $e) {
            throw self::http($e);
        }
        if ($reader['external_id'] === '') {
            throw new HttpException(502, 'provider_error', 'De betaalaanbieder gaf geen terminal terug.');
        }
        $id = $this->repo->insertTerminal($org, $locationId, $provider['id'], $reader['external_id'], $name, $reader['status']);
        $this->audit->record($org, 'terminal.paired', $locationId, $userId, null, 'payment_terminal', $id, ['name' => $name, 'provider' => $provider['provider']]);

        return $this->terminalView((array) $this->repo->terminal($org, $id));
    }

    /** @return array{online: bool, state: ?string, battery: ?int, status: string} */
    public function terminalStatus(int $org, int $terminalId): array
    {
        $t = $this->terminalOf($org, $terminalId);
        [, $impl, $config] = $this->provider($org);
        try {
            $s = $impl->readerStatus($config, $t['external_id']);
        } catch (ProviderException $e) {
            throw self::http($e);
        }

        return $s + ['status' => $t['status']];
    }

    public function removeTerminal(int $org, int $userId, int $terminalId): void
    {
        $t = $this->terminalOf($org, $terminalId);
        [, $impl, $config] = $this->provider($org);
        try {
            $impl->deleteReader($config, $t['external_id']);
        } catch (ProviderException $e) {
            if ($e->errorCode() !== 'provider_not_found') {
                throw self::http($e);
            }
        }
        $this->db->transaction(function () use ($org, $terminalId): void {
            $this->repo->unassignTerminal($org, $terminalId);
            $this->repo->updateTerminal($org, $terminalId, ['is_active' => 0, 'status' => 'expired']);
        });
        $this->audit->record($org, 'terminal.removed', $t['location_id'], $userId, null, 'payment_terminal', $terminalId, ['name' => $t['name']]);
    }

    public function assign(int $org, int $userId, int $deviceId, ?int $terminalId, int $deviceLocationId): void
    {
        if ($terminalId !== null) {
            $t = $this->terminalOf($org, $terminalId);
            if ($t['location_id'] !== $deviceLocationId || !$t['is_active']) {
                throw ValidationException::field('terminal_id', 'Kies een terminal van dezelfde vestiging.');
            }
        }
        $this->repo->assign($org, $deviceId, $terminalId);
        $this->audit->record($org, 'terminal.assigned', $deviceLocationId, $userId, null, 'device', $deviceId, ['terminal_id' => $terminalId]);
    }

    /** Betaald zonder ticket, afgehandeld buiten de kassa (bv. terugbetaald in de SumUp-app). */
    public function resolve(int $org, int $userId, int $paymentId, string $note): void
    {
        $this->db->transaction(function () use ($org, $userId, $paymentId, $note): void {
            $p = $this->repo->payment($org, $paymentId, true);
            if ($p === null) {
                throw HttpException::notFound();
            }
            if ($p['status'] !== 'succeeded' || $p['ticket_id'] !== null || $p['resolved_at'] !== null) {
                throw HttpException::conflict('not_unattached', 'Deze betaling hangt al aan een ticket of is al afgehandeld.');
            }
            $this->repo->updatePayment($org, $paymentId, ['resolved_at' => $this->now(), 'resolved_by_user_id' => $userId, 'resolution_note' => $note]);
            $this->audit->record($org, 'terminal.payment_resolved', $p['location_id'], $userId, null, 'terminal_payment', $paymentId, [
                'amount_cents' => $p['amount_cents'], 'tip_cents' => $p['tip_cents'], 'note' => $note,
            ]);
        });
    }

    /** Vestiging van een terminal of terminalbetaling (voor de rechtencontrole in beheer). */
    public function locationOf(int $org, string $kind, int $id): int
    {
        $row = $kind === 'terminal' ? $this->repo->terminal($org, $id) : $this->repo->payment($org, $id);
        if ($row === null) {
            throw HttpException::notFound();
        }

        return (int) $row['location_id'];
    }

    /** @return array<string, mixed>|null */
    public function terminalOfDeviceForAdmin(int $org, int $deviceId): ?array
    {
        return $this->repo->posDevice($org, $deviceId);
    }

    // ================================================================ kassa

    /** @return array{terminal: ?array<string, mixed>, unattached: list<array<string, mixed>>} */
    public function deviceInfo(array $device): array
    {
        $t = $this->repo->deviceTerminal($device['organization_id'], $device['id']);
        if ($t !== null && ($pending = $this->repo->pendingOnTerminal($device['organization_id'], $t['id'])) !== null) {
            // Bv. kassa herladen tijdens het wachten: niemand vraagt die betaling nog op. Zo komt
            // ze toch op "betaald" (en dus in de lijst hieronder) of "mislukt".
            $this->refresh($pending, false);
        }

        return [
            'terminal' => $t === null ? null : ['id' => $t['id'], 'name' => $t['name'], 'simulator' => $t['provider'] === 'simulator'],
            'unattached' => array_map(fn (array $x): array => $this->paymentView($x), $this->repo->unattached($device['organization_id'], $device['location_id'])),
        ];
    }

    /**
     * Start een betaling op de terminal van dit toestel. Idempotent op uuid.
     *
     * @param array<string, mixed> $data uuid, amount_cents, tip_cents, description?
     * @return array<string, mixed>
     */
    public function start(array $device, array $staff, array $data): array
    {
        if (!in_array(Permission::PAYMENTS_TAKE, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht om af te rekenen.');
        }
        $in = new Input($data);
        $uuid = (string) $in->string('uuid', true, 36);
        $amount = (int) $in->int('amount_cents', true, 1, self::MAX_CENTS);
        $tip = (int) ($in->int('tip_cents', false, 0, self::MAX_CENTS) ?? 0);
        $description = $in->string('description', false, 80);
        $in->validate();
        if (!Uuid::isValid($uuid)) {
            throw ValidationException::field('uuid', 'Ongeldige UUID.');
        }
        if ($tip > $amount) {
            throw ValidationException::field('tip_cents', 'De fooi is groter dan het bedrag. Klopt dat?');
        }
        $org = $device['organization_id'];
        $existing = $this->repo->paymentByUuid(Uuid::toBinary($uuid));
        if ($existing !== null) {
            if ($existing['organization_id'] !== $org || $existing['device_id'] !== $device['id']) {
                throw HttpException::conflict('uuid_in_use', 'Deze betaling hoort bij een ander toestel.');
            }

            return $this->paymentView($this->refresh($existing, false));
        }
        $terminal = $this->repo->deviceTerminal($org, $device['id']);
        if ($terminal === null) {
            throw HttpException::conflict('no_terminal', 'Aan dit toestel hangt geen betaalterminal (Beheer → Toestellen → Betaalterminal).');
        }
        $busy = $this->repo->pendingOnTerminal($org, $terminal['id']);
        if ($busy !== null) {
            $busy = $this->refresh($busy, true);
            if ($busy['status'] === 'pending') {
                throw HttpException::conflict('terminal_busy', 'De terminal is nog bezig met een andere betaling. Rond die eerst af of annuleer ze.');
            }
        }
        [$provider, $impl, $config] = $this->provider($org);
        try {
            $id = $this->repo->insertPayment([
                'uuid' => Uuid::toBinary($uuid), 'organization_id' => $org, 'location_id' => $device['location_id'], 'terminal_id' => $terminal['id'],
                'device_id' => $device['id'], 'user_id' => $staff['id'], 'kind' => 'sale', 'amount_cents' => $amount, 'tip_cents' => $tip,
                'status' => 'pending', 'created_at' => $this->now(),
            ]);
        } catch (PDOException $e) {
            // Gelijktijdig gestart op dezelfde terminal (unieke sleutel op de lopende betaling).
            throw HttpException::conflict('terminal_busy', 'De terminal is nog bezig met een andere betaling.');
        }
        try {
            $ids = $impl->startCheckout($config, $terminal['external_id'], $amount + $tip, $uuid, $description ?? ('HorecaPOS ' . substr($uuid, 0, 8)), $this->webhookUrl($provider));
            $this->repo->updatePayment($org, $id, [
                'provider_checkout_id' => $ids['checkout_id'],
                'provider_client_txn_id' => $ids['client_transaction_id'] ?? $ids['checkout_id'],
                'checked_at' => $this->now(),
            ]);
        } catch (ProviderException $e) {
            $this->repo->updatePayment($org, $id, ['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 200), 'completed_at' => $this->now()]);
        }

        return $this->paymentView((array) $this->repo->payment($org, $id));
    }

    /**
     * Sprint 26: betaling met een QR-code op het scherm (kiosk), zonder terminal. Idempotent op uuid.
     *
     * @param array<string, mixed> $data uuid, amount_cents, description?
     * @return array<string, mixed> betaling met qr_url (de inhoud van de QR-code)
     */
    public function startQr(array $device, array $staff, array $data): array
    {
        if (!in_array(Permission::PAYMENTS_TAKE, $staff['permissions'], true)) {
            throw HttpException::forbidden('Je hebt geen recht om af te rekenen.');
        }
        $in = new Input($data);
        $uuid = (string) $in->string('uuid', true, 36);
        $amount = (int) $in->int('amount_cents', true, 1, self::MAX_CENTS);
        $description = $in->string('description', false, 80);
        $in->validate();
        if (!Uuid::isValid($uuid)) {
            throw ValidationException::field('uuid', 'Ongeldige UUID.');
        }
        $org = $device['organization_id'];
        $existing = $this->repo->paymentByUuid(Uuid::toBinary($uuid));
        if ($existing !== null) {
            if ($existing['organization_id'] !== $org || $existing['device_id'] !== $device['id'] || $existing['channel'] !== 'qr') {
                throw HttpException::conflict('uuid_in_use', 'Deze betaling hoort bij een ander toestel.');
            }

            return $this->paymentView($this->refresh($existing, false));
        }
        $qr = $this->qrProvider($org);
        if ($qr === null) {
            throw HttpException::conflict('qr_not_configured', 'Betalen met een QR-code is niet ingesteld (Beheer → Toestellen → Betaalterminal → QR-betaling).');
        }
        [$provider, $impl, $config] = $qr;
        $id = $this->repo->insertPayment([
            'uuid' => Uuid::toBinary($uuid), 'organization_id' => $org, 'location_id' => $device['location_id'], 'terminal_id' => null,
            'device_id' => $device['id'], 'user_id' => $staff['id'], 'kind' => 'sale', 'channel' => 'qr', 'provider' => $provider['provider'],
            'amount_cents' => $amount, 'tip_cents' => 0, 'status' => 'pending', 'created_at' => $this->now(),
        ]);
        try {
            $r = $impl->startQr($config, $amount, $uuid, $description ?? ('HorecaPOS ' . substr($uuid, 0, 8)), $this->webhookUrl($provider), $this->appUrl() . '/betaald');
            $this->repo->updatePayment($org, $id, [
                'provider_checkout_id' => $r['checkout_id'], 'provider_client_txn_id' => $r['checkout_id'],
                'qr_url' => mb_substr($r['url'], 0, 500), 'checked_at' => $this->now(),
            ]);
        } catch (ProviderException $e) {
            $this->repo->updatePayment($org, $id, ['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 200), 'completed_at' => $this->now()]);
        }

        return $this->paymentView((array) $this->repo->payment($org, $id));
    }

    /** @return array<string, mixed> status van een terminalbetaling (vraagt zo nodig de aanbieder) */
    public function show(array $device, string $uuid): array
    {
        return $this->paymentView($this->refresh($this->devicePayment($device, $uuid), false));
    }

    /** @return array<string, mixed> */
    public function cancel(array $device, string $uuid): array
    {
        $p = $this->devicePayment($device, $uuid);
        if ($p['status'] !== 'pending') {
            return $this->paymentView($p);
        }
        $this->repo->updatePayment($p['organization_id'], $p['id'], ['cancel_requested_at' => $this->now()]);
        try {
            [, $impl, $config] = $this->providerFor($p);
            $impl->terminate($config, $this->externalId($p), $p);
        } catch (ProviderException|HttpException) {
            // Geen bevestiging mogelijk; de status volgt via opvragen of webhook.
        }

        return $this->paymentView($this->refresh((array) $this->repo->payment($p['organization_id'], $p['id']), true));
    }

    /**
     * Webhook van de aanbieder. De inhoud wordt niet vertrouwd: de server vraagt de status zelf
     * opnieuw op (H5). Antwoordt altijd kort en zonder details.
     */
    public function webhook(string $token, array $body): void
    {
        $provider = $this->repo->providerByWebhookHash(hash('sha256', $token));
        if ($provider === null) {
            return;
        }
        $payload = is_array($body['payload'] ?? null) ? $body['payload'] : [];
        // SumUp stuurt JSON met payload; Mollie stuurt enkel id=tr_… (formulier).
        $clientTxn = $provider['provider'] === 'mollie' ? ($body['id'] ?? null) : ($payload['client_transaction_id'] ?? $payload['transaction_id'] ?? null);
        if (!is_string($clientTxn) || $clientTxn === '' || strlen($clientTxn) > 64) {
            return;
        }
        $p = $this->repo->paymentByClientTxn($provider['organization_id'], $clientTxn);
        if ($p !== null && !$provider['is_active'] && $p['channel'] !== 'qr') {
            return; // Sprint 26: een niet-actieve aanbieder meldt alleen QR-betalingen
        }
        if ($p !== null && in_array($p['status'], ['pending', 'expired'], true)) {
            $this->refresh($p, true);
        }
    }

    // ================================================================ koppeling met tickets (in de tickettransactie)

    /**
     * Vergrendelt een geslaagde, nog vrije terminalbetaling voor een ticket. Bedrag en fooi moeten
     * exact overeenkomen met de kaartbetaling op het ticket.
     *
     * @return array<string, mixed>
     */
    public function lockForTicket(int $org, int $locationId, string $uuid, int $amountCents, int $tipCents): array
    {
        if (!Uuid::isValid($uuid)) {
            throw ValidationException::field('payments', 'Ongeldige terminalbetaling.');
        }
        $p = $this->repo->paymentByUuid(Uuid::toBinary($uuid), true);
        if ($p === null || $p['organization_id'] !== $org || $p['location_id'] !== $locationId || $p['kind'] !== 'sale') {
            throw ValidationException::field('payments', 'Onbekende terminalbetaling.');
        }
        if ($p['status'] !== 'succeeded') {
            throw HttpException::conflict('terminal_not_paid', 'De terminal meldt (nog) geen geslaagde betaling.');
        }
        if ($p['ticket_id'] !== null || $p['resolved_at'] !== null) {
            throw HttpException::conflict('terminal_payment_used', 'Deze kaartbetaling hangt al aan een ander ticket of is afgehandeld.');
        }
        if ($p['amount_cents'] !== $amountCents || $p['tip_cents'] !== $tipCents) {
            throw ValidationException::field('payments', sprintf('De terminal betaalde %s + fooi %s; dat moet ook op het ticket staan.', self::euro($p['amount_cents']), self::euro($p['tip_cents'])));
        }

        return $p;
    }

    public function attach(int $org, int $terminalPaymentId, int $ticketId): void
    {
        $affected = $this->db->query(
            'UPDATE POS_terminal_payments SET ticket_id = ? WHERE organization_id = ? AND id = ? AND ticket_id IS NULL',
            [$ticketId, $org, $terminalPaymentId],
        )->rowCount();
        if ($affected !== 1) {
            throw HttpException::conflict('terminal_payment_used', 'Deze kaartbetaling hangt al aan een ander ticket.');
        }
    }

    /**
     * Terugbetaling op de kaart via de aanbieder (H8), vóór het creditticket gemaakt wordt.
     * Idempotent op $uuid (= ticket_uuid van het creditticket).
     *
     * @return array<string, mixed> de geslaagde terugbetaling
     */
    public function refundForTicket(array $device, array $staff, int $originalTicketId, int $amountCents, string $uuid): array
    {
        $org = $device['organization_id'];
        $existing = $this->repo->paymentByUuid(Uuid::toBinary($uuid));
        if ($existing !== null) {
            if ($existing['kind'] !== 'refund' || $existing['organization_id'] !== $org) {
                throw HttpException::conflict('uuid_in_use', 'Deze sleutel is al gebruikt.');
            }
            if ($existing['status'] === 'succeeded') {
                return $existing;
            }
            throw new HttpException(502, 'terminal_refund_failed', 'Terugbetalen op de kaart lukte niet: ' . ($existing['failure_reason'] ?? 'onbekende fout') . '. Probeer opnieuw met een nieuwe poging of betaal cash terug.');
        }
        $sale = null;
        foreach ($this->repo->salesOfTicket($org, $originalTicketId) as $s) {
            $left = $s['amount_cents'] + $s['tip_cents'] - $this->repo->refundedCents($org, $s['id']);
            if ($left >= $amountCents) {
                $sale = $s;
                break;
            }
        }
        if ($sale === null) {
            throw HttpException::conflict('no_terminal_sale', 'Dit ticket werd niet (of niet voor dit bedrag) via de terminal betaald. Kies een andere manier van terugbetalen.');
        }
        if ($sale['provider_transaction_id'] === null) {
            throw HttpException::conflict('no_terminal_sale', 'De transactie van SumUp is niet gekend; betaal terug in de SumUp-app en registreer het manueel.');
        }
        [, $impl, $config] = $this->providerFor($sale);
        $id = $this->repo->insertPayment([
            'uuid' => Uuid::toBinary($uuid), 'organization_id' => $org, 'location_id' => $device['location_id'], 'terminal_id' => $sale['terminal_id'],
            'channel' => $sale['channel'], 'provider' => $sale['provider'],
            'device_id' => $device['id'], 'user_id' => $staff['id'], 'kind' => 'refund', 'refund_of_id' => $sale['id'], 'amount_cents' => $amountCents,
            'tip_cents' => 0, 'status' => 'pending', 'created_at' => $this->now(),
        ]);
        try {
            $impl->refund($config, (string) $sale['provider_transaction_id'], $amountCents);
        } catch (ProviderException $e) {
            $this->repo->updatePayment($org, $id, ['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 200), 'completed_at' => $this->now()]);
            throw new HttpException(502, 'terminal_refund_failed', 'Terugbetalen op de kaart lukte niet: ' . $e->getMessage());
        }
        $this->repo->updatePayment($org, $id, ['status' => 'succeeded', 'completed_at' => $this->now(), 'provider_reference' => $sale['provider_reference']]);
        $this->audit->record($org, 'terminal.refund', $device['location_id'], $staff['id'], $device['id'], 'terminal_payment', $id, [
            'refund_of' => $sale['id'], 'amount_cents' => $amountCents,
        ]);

        return (array) $this->repo->payment($org, $id);
    }

    // ================================================================ intern

    /**
     * Vraagt de status aan de aanbieder als dat nodig is (lopend of verlopen), hoogstens om de
     * 1,5 s per betaling, tenzij $force.
     *
     * @return array<string, mixed>
     */
    private function refresh(array $p, bool $force): array
    {
        if (!in_array($p['status'], ['pending', 'expired'], true)) {
            return $p;
        }
        $now = $this->clock->now();
        $age = $now->getTimestamp() - strtotime($p['created_at'] . ' UTC');
        if (!$force && $p['checked_at'] !== null && ($now->getTimestamp() - strtotime($p['checked_at'] . ' UTC')) < 2 && $p['status'] === 'pending') {
            return $p;
        }
        if ($p['status'] === 'expired' && !$force) {
            return $p;
        }
        try {
            [, $impl, $config] = $this->providerFor($p);
            $s = $impl->checkoutStatus($config, $this->externalId($p), $p);
        } catch (ProviderException|HttpException) {
            $this->repo->updatePayment($p['organization_id'], $p['id'], ['checked_at' => SystemClock::toDb($now)]);

            return (array) $this->repo->payment($p['organization_id'], $p['id']);
        }
        $fields = ['checked_at' => SystemClock::toDb($now)];
        if ($s['status'] !== 'pending') {
            $fields += [
                'status' => $s['status'],
                'failure_reason' => $s['reason'] !== null ? mb_substr($s['reason'], 0, 200) : null,
                'provider_transaction_id' => $s['transaction_id'] ?? $p['provider_transaction_id'],
                'provider_reference' => $s['reference'] ?? $p['provider_reference'],
                'completed_at' => SystemClock::toDb($now),
            ];
        } elseif ($p['status'] === 'pending' && $age > self::EXPIRE_AFTER) {
            $fields += ['status' => 'expired', 'failure_reason' => 'Geen antwoord van de terminal.', 'completed_at' => SystemClock::toDb($now)];
        } elseif ($p['status'] === 'pending' && $age > self::TERMINATE_AFTER && $p['cancel_requested_at'] === null) {
            $fields['cancel_requested_at'] = SystemClock::toDb($now);
            try {
                $impl->terminate($config, $this->externalId($p), $p);
            } catch (ProviderException) {
                // zie cancel()
            }
        }
        // Alleen bijwerken als de rij nog dezelfde status heeft (gelijktijdige webhook en kassa).
        $set = implode(', ', array_map(static fn (string $c): string => "$c = ?", array_keys($fields)));
        $this->db->query("UPDATE POS_terminal_payments SET $set WHERE organization_id = ? AND id = ? AND status = ?", array_merge(array_values($fields), [$p['organization_id'], $p['id'], $p['status']]));

        return (array) $this->repo->payment($p['organization_id'], $p['id']);
    }

    /** @return array<string, mixed> */
    private function devicePayment(array $device, string $uuid): array
    {
        if (!Uuid::isValid($uuid)) {
            throw HttpException::notFound();
        }
        $p = $this->repo->paymentByUuid(Uuid::toBinary($uuid));
        if ($p === null || $p['organization_id'] !== $device['organization_id'] || $p['location_id'] !== $device['location_id']) {
            throw HttpException::notFound();
        }

        return $p;
    }

    /** @return array{0: array<string, mixed>, 1: TerminalProvider, 2: array<string, mixed>} */
    private function provider(int $org): array
    {
        $p = $this->repo->activeProvider($org);
        if ($p === null) {
            throw HttpException::conflict('provider_not_configured', 'Er is nog geen betaalaanbieder ingesteld (Beheer → Toestellen → Betaalterminal).');
        }

        return $this->implementation($p);
    }

    /**
     * Sprint 26: QR-betaling. De oefenterminal als die actief is (oefenen), anders Mollie met een
     * sleutel (ook als SumUp de aanbieder van de terminals is).
     *
     * @return array{0: array<string, mixed>, 1: TerminalProvider&QrProvider, 2: array<string, mixed>}|null
     */
    private function qrProvider(int $org): ?array
    {
        $active = $this->repo->activeProvider($org);
        $row = $active !== null && $active['provider'] === 'simulator' ? $active : $this->repo->providerByType($org, 'mollie');
        if ($row === null || ($row['provider'] === 'mollie' && $row['api_key_encrypted'] === null)) {
            return null;
        }
        // Mollie stuurt de klant na betaling terug naar APP_URL/betaald en meldt de betaling via
        // de webhook: zonder https-adres (APP_URL) kan dat niet.
        if ($row['provider'] === 'mollie' && !str_starts_with($this->appUrl(), 'https://')) {
            return null;
        }
        $impl = $this->implementation($row);
        if (!$impl[1] instanceof QrProvider) {
            return null;
        }

        /** @var array{0: array<string, mixed>, 1: TerminalProvider&QrProvider, 2: array<string, mixed>} $impl */
        return $impl;
    }

    /**
     * De aanbieder van een bestaande betaling: bij QR de aanbieder waarmee ze startte, anders de
     * actieve aanbieder (terminals).
     *
     * @return array{0: array<string, mixed>, 1: TerminalProvider, 2: array<string, mixed>}
     */
    private function providerFor(array $payment): array
    {
        if ($payment['channel'] !== 'qr') {
            return $this->provider($payment['organization_id']);
        }
        $row = $this->repo->providerByType($payment['organization_id'], (string) $payment['provider']);
        if ($row === null) {
            throw HttpException::conflict('provider_not_configured', 'De aanbieder van deze QR-betaling is niet meer ingesteld.');
        }

        return $this->implementation($row);
    }

    private function externalId(array $payment): string
    {
        if ($payment['terminal_id'] === null) {
            return '';
        }

        return (string) ($this->repo->terminal($payment['organization_id'], $payment['terminal_id'])['external_id'] ?? '');
    }

    /** @return array{0: array<string, mixed>, 1: TerminalProvider, 2: array<string, mixed>} */
    private function implementation(array $p): array
    {
        if ($p['provider'] === 'simulator') {
            return [$p, new SimulatorProvider($this->clock), []];
        }
        $env = (string) $this->config->get('app.env', 'production');
        if ($p['provider'] === 'mollie') {
            $base = (string) $this->config->get('payments.mollie_base_url', MollieClient::BASE_URL);
            if (!str_starts_with($base, 'https://') && !in_array($env, ['local', 'testing'], true)) {
                throw new HttpException(500, 'provider_misconfigured', 'Het adres van de betaalaanbieder moet https zijn.');
            }

            return [$p, new MollieTerminalProvider(new MollieClient($this->http)), [
                'base_url' => $base,
                'api_key' => $p['api_key_encrypted'] !== null ? $this->secrets->decrypt($p['api_key_encrypted'], self::PURPOSE_MOLLIE) : '',
            ]];
        }
        $base = (string) $this->config->get('payments.sumup_base_url', 'https://api.sumup.com');
        if (!str_starts_with($base, 'https://') && !in_array($env, ['local', 'testing'], true)) {
            throw new HttpException(500, 'provider_misconfigured', 'Het adres van de betaalaanbieder moet https zijn.');
        }

        return [$p, new SumUpProvider($this->http), [
            'base_url' => $base,
            'merchant_code' => $p['merchant_code'],
            'api_key' => $p['api_key_encrypted'] !== null ? $this->secrets->decrypt($p['api_key_encrypted'], self::PURPOSE_API_KEY) : '',
            'affiliate_app_id' => $p['affiliate_app_id'] ?? '',
            'affiliate_key' => $p['affiliate_key_encrypted'] !== null ? $this->secrets->decrypt($p['affiliate_key_encrypted'], self::PURPOSE_AFFILIATE) : '',
        ]];
    }

    /** Webhook-adres (alleen als APP_URL https is; anders volstaat opvragen). */
    private function webhookUrl(array $provider): ?string
    {
        if (!in_array($provider['provider'], ['sumup', 'mollie'], true)) {
            return null;
        }
        $url = $this->appUrl();
        if (!str_starts_with($url, 'https://')) {
            return null;
        }
        $token = $this->secrets->decrypt($provider['webhook_token_encrypted'], self::PURPOSE_WEBHOOK);

        return $url . '/api/v1/webhooks/' . $provider['provider'] . '/' . $token;
    }

    /** APP_URL met het basispad, zonder slash op het einde. */
    private function appUrl(): string
    {
        $url = rtrim((string) $this->config->get('app.url', ''), '/');
        $base = trim((string) $this->config->get('app.base_path', ''), '/');

        return $url . ($base !== '' && !str_ends_with($url, '/' . $base) ? '/' . $base : '');
    }

    /** @return array<string, mixed> */
    private function terminalOf(int $org, int $id): array
    {
        $t = $this->repo->terminal($org, $id);
        if ($t === null || !$t['is_active']) {
            throw HttpException::notFound();
        }

        return $t;
    }

    /** @return array<string, mixed> */
    private function terminalView(array $t): array
    {
        return ['id' => $t['id'], 'name' => $t['name'], 'status' => $t['status'], 'provider' => $t['provider'], 'external_id' => $t['external_id']];
    }

    /** @return array<string, mixed> */
    private function paymentView(array $p): array
    {
        return [
            'id' => $p['id'], 'uuid' => Uuid::toString($p['uuid']), 'kind' => $p['kind'], 'channel' => $p['channel'] ?? 'terminal', 'status' => $p['status'],
            // Sprint 26: alleen zolang er betaald moet worden (de QR-code op de kiosk).
            'qr_url' => ($p['channel'] ?? 'terminal') === 'qr' && $p['status'] === 'pending' ? $p['qr_url'] : null,
            'amount_cents' => $p['amount_cents'], 'tip_cents' => $p['tip_cents'], 'reason' => $p['failure_reason'],
            'reference' => $p['provider_reference'], 'ticket_id' => $p['ticket_id'], 'created_at' => $p['created_at'],
            'completed_at' => $p['completed_at'], 'cancel_requested' => $p['cancel_requested_at'] !== null,
            'resolved' => $p['resolved_at'] !== null, 'resolution_note' => $p['resolution_note'],
        ];
    }

    private static function http(ProviderException $e): HttpException
    {
        return new HttpException(match ($e->errorCode()) {
            'provider_not_configured' => 409,
            'terminal_unavailable' => 409,
            'provider_not_found' => 404,
            'provider_busy' => 503,
            default => 502,
        }, $e->errorCode(), $e->getMessage());
    }

    private function now(): string
    {
        return SystemClock::toDb($this->clock->now());
    }

    private static function euro(int $cents): string
    {
        return '€ ' . number_format($cents / 100, 2, ',', '.');
    }
}
