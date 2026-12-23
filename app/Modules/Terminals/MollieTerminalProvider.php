<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

use App\Services\Mollie\MollieClient;
use App\Services\Mollie\MollieException;

/**
 * Mollie-terminal (point of sale, N13). Een terminal koppel je in het Mollie-dashboard; in HorecaPOS
 * kies je hem uit de lijst (de "koppelcode" is het terminal-id, bv. term_…). Een betaling is een gewone
 * Mollie-betaling met method=pointofsale en terminalId; annuleren met DELETE zolang isCancelable.
 * $config: api_key, base_url.
 */
final class MollieTerminalProvider implements TerminalProvider, QrProvider
{
    public function __construct(private MollieClient $mollie)
    {
    }

    public function pair(array $config, string $pairingCode, string $name): array
    {
        $t = $this->call($config, 'GET', 'terminals/' . rawurlencode($pairingCode));

        return self::reader($t, $name);
    }

    public function readers(array $config): array
    {
        $r = $this->call($config, 'GET', 'terminals?limit=250');

        return array_values(array_map(static fn (array $t): array => self::reader($t, null), array_filter((array) ($r['_embedded']['terminals'] ?? []), 'is_array')));
    }

    public function readerStatus(array $config, string $externalId): array
    {
        $t = $this->call($config, 'GET', 'terminals/' . rawurlencode($externalId));

        // Mollie meldt geen online/batterij; "active" = klaar om te betalen.
        return ['online' => ($t['status'] ?? '') === 'active', 'state' => isset($t['status']) ? (string) $t['status'] : null, 'battery' => null];
    }

    public function deleteReader(array $config, string $externalId): void
    {
        // Een Mollie-terminal blijft aan je Mollie-account hangen; hier alleen loskoppelen in HorecaPOS.
    }

    public function startCheckout(array $config, string $externalId, int $totalCents, string $uuid, string $description, ?string $returnUrl): array
    {
        $body = [
            'amount' => MollieClient::amount($totalCents),
            'description' => mb_substr($description, 0, 100),
            'method' => 'pointofsale',
            'terminalId' => $externalId,
            'metadata' => ['horecapos_uuid' => $uuid],
        ];
        if ($returnUrl !== null) {
            $body['webhookUrl'] = $returnUrl;
        }
        $p = $this->call($config, 'POST', 'payments', $body, $uuid);
        $id = isset($p['id']) ? (string) $p['id'] : null;

        return ['checkout_id' => $id, 'client_transaction_id' => $id];
    }

    /**
     * Sprint 26: QR-betaling. Een gewone Mollie-betaling met Bancontact; de QR-code op de kiosk
     * bevat de betaalpagina (_links.checkout.href). Met de gsm-camera geopend start ze de
     * Bancontact-app (of Payconiq by Bancontact).
     */
    public function startQr(array $config, int $totalCents, string $uuid, string $description, ?string $webhookUrl, string $redirectUrl): array
    {
        $body = [
            'amount' => MollieClient::amount($totalCents),
            'description' => mb_substr($description, 0, 100),
            'method' => 'bancontact',
            'redirectUrl' => $redirectUrl,
            'metadata' => ['horecapos_uuid' => $uuid],
        ];
        if ($webhookUrl !== null) {
            $body['webhookUrl'] = $webhookUrl;
        }
        $p = $this->call($config, 'POST', 'payments', $body, $uuid);
        $id = isset($p['id']) && is_string($p['id']) ? $p['id'] : '';
        $url = $p['_links']['checkout']['href'] ?? null;
        if ($id === '' || !is_string($url) || !str_starts_with($url, 'https://')) {
            throw new ProviderException('provider_error', 'Mollie gaf geen betaalpagina terug.');
        }

        return ['checkout_id' => $id, 'url' => $url];
    }

    public function checkoutStatus(array $config, string $externalId, array $payment): array
    {
        $id = $payment['provider_checkout_id'] ?? null;
        if ($id === null) {
            return ['status' => 'pending', 'reason' => null, 'transaction_id' => null, 'reference' => null];
        }
        $p = $this->call($config, 'GET', 'payments/' . rawurlencode((string) $id));
        $status = match ($p['status'] ?? 'open') {
            'paid' => 'succeeded',
            'failed', 'expired' => 'failed',
            'canceled' => 'cancelled',
            default => 'pending',
        };
        $card = isset($p['details']['cardNumber']) ? '•••• ' . $p['details']['cardNumber'] : null;

        return [
            'status' => $status,
            'reason' => match ($p['status'] ?? '') {
                'failed' => 'Kaart geweigerd of betaling mislukt.',
                'expired' => 'Er werd te lang niet betaald.',
                'canceled' => 'Geannuleerd.',
                default => null,
            },
            'transaction_id' => $status === 'succeeded' ? (string) $id : null,
            'reference' => $status === 'succeeded' ? mb_substr(trim((string) $id . ' ' . ($card ?? '')), 0, 40) : null,
        ];
    }

    public function terminate(array $config, string $externalId, array $payment = []): void
    {
        $id = $payment['provider_checkout_id'] ?? null;
        if ($id !== null) {
            $this->call($config, 'DELETE', 'payments/' . rawurlencode((string) $id));
        }
    }

    public function refund(array $config, string $transactionId, int $amountCents): void
    {
        $this->call($config, 'POST', 'payments/' . rawurlencode($transactionId) . '/refunds', ['amount' => MollieClient::amount($amountCents), 'description' => 'Terugbetaling HorecaPOS']);
    }

    /** @param array<string, mixed> $t @return array{external_id: string, name: string, status: string} */
    private static function reader(array $t, ?string $name): array
    {
        return [
            'external_id' => (string) ($t['id'] ?? ''),
            'name' => $name ?? trim((string) ($t['description'] ?? '') !== '' ? (string) $t['description'] : trim(($t['brand'] ?? '') . ' ' . ($t['model'] ?? ''))),
            'status' => match ($t['status'] ?? '') { 'active' => 'paired', 'inactive' => 'expired', default => 'processing' },
        ];
    }

    /** @param array<string, mixed>|null $body @return array<string, mixed> */
    private function call(array $config, string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): array
    {
        try {
            return $this->mollie->call((string) ($config['api_key'] ?? ''), $method, $path, $body, $idempotencyKey, (string) ($config['base_url'] ?? MollieClient::BASE_URL));
        } catch (MollieException $e) {
            $code = match ($e->errorCode()) {
                'mollie_not_configured' => 'provider_not_configured',
                'mollie_unreachable' => 'provider_unreachable',
                'mollie_unauthorized' => 'provider_unauthorized',
                'mollie_not_found' => 'provider_not_found',
                'mollie_invalid' => 'terminal_unavailable',
                'mollie_busy' => 'provider_busy',
                default => 'provider_error',
            };
            throw new ProviderException($code, $e->getMessage(), $e->httpStatus());
        }
    }
}
