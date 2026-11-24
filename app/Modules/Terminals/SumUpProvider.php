<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

use App\Services\Http\HttpTransport;
use App\Services\Http\TransportException;

/**
 * SumUp Cloud API (Solo-terminal). Paden en velden volgens de officiële SDK @sumup/sdk 0.2.5:
 * - POST /v0.1/merchants/{mc}/readers {pairing_code, name}
 * - GET  /v0.1/merchants/{mc}/readers → {items: [...]}
 * - GET  /v0.1/merchants/{mc}/readers/{id}/status → {data: {status: ONLINE|OFFLINE, state, battery_level}}
 * - POST /v0.1/merchants/{mc}/readers/{id}/checkout → {data: {checkout_id, client_transaction_id}}
 * - GET  /v0.1/merchants/{mc}/readers/{id}/checkout/{checkout_id} → {data: {status: pending|successful|failed|cancelled, payment_failure_reason}}
 * - POST /v0.1/merchants/{mc}/readers/{id}/terminate
 * - GET  /v2.1/merchants/{mc}/transactions?client_transaction_id=… → {id, transaction_code, simple_status}
 * - POST /v1.0/merchants/{mc}/payments/{transaction_id}/refunds {amount}
 * Authenticatie: "Authorization: Bearer <API-sleutel>".
 */
final class SumUpProvider implements TerminalProvider
{
    public function __construct(private HttpTransport $http)
    {
    }

    public function pair(array $config, string $pairingCode, string $name): array
    {
        $r = $this->call($config, 'POST', $this->merchant($config) . '/readers', ['pairing_code' => $pairingCode, 'name' => $name]);

        return self::reader($r);
    }

    public function readers(array $config): array
    {
        $r = $this->call($config, 'GET', $this->merchant($config) . '/readers');

        return array_values(array_map([self::class, 'reader'], array_filter((array) ($r['items'] ?? []), 'is_array')));
    }

    public function readerStatus(array $config, string $externalId): array
    {
        $r = $this->call($config, 'GET', $this->merchant($config) . '/readers/' . rawurlencode($externalId) . '/status');
        $d = (array) ($r['data'] ?? []);

        return [
            'online' => ($d['status'] ?? '') === 'ONLINE',
            'state' => isset($d['state']) ? (string) $d['state'] : null,
            'battery' => isset($d['battery_level']) ? (int) round((float) $d['battery_level']) : null,
        ];
    }

    public function deleteReader(array $config, string $externalId): void
    {
        $this->call($config, 'DELETE', $this->merchant($config) . '/readers/' . rawurlencode($externalId));
    }

    public function startCheckout(array $config, string $externalId, int $totalCents, string $uuid, string $description, ?string $returnUrl): array
    {
        $body = [
            'total_amount' => ['value' => $totalCents, 'currency' => 'EUR', 'minor_unit' => 2],
            'description' => mb_substr($description, 0, 100),
        ];
        if ($returnUrl !== null) {
            $body['return_url'] = $returnUrl;
        }
        if (($config['affiliate_app_id'] ?? '') !== '' && ($config['affiliate_key'] ?? '') !== '') {
            $body['affiliate'] = ['app_id' => $config['affiliate_app_id'], 'key' => $config['affiliate_key'], 'foreign_transaction_id' => $uuid];
        }
        $r = $this->call($config, 'POST', $this->merchant($config) . '/readers/' . rawurlencode($externalId) . '/checkout', $body);
        $d = (array) ($r['data'] ?? []);

        return [
            'checkout_id' => isset($d['checkout_id']) ? (string) $d['checkout_id'] : null,
            'client_transaction_id' => isset($d['client_transaction_id']) ? (string) $d['client_transaction_id'] : null,
        ];
    }

    public function checkoutStatus(array $config, string $externalId, array $payment): array
    {
        $status = 'pending';
        $reason = null;
        if (($payment['provider_checkout_id'] ?? null) !== null) {
            $r = $this->call($config, 'GET', $this->merchant($config) . '/readers/' . rawurlencode($externalId) . '/checkout/' . rawurlencode((string) $payment['provider_checkout_id']));
            $d = (array) ($r['data'] ?? []);
            $status = match ($d['status'] ?? 'pending') {
                'successful' => 'succeeded',
                'failed' => 'failed',
                'cancelled' => 'cancelled',
                default => 'pending',
            };
            $reason = isset($d['payment_failure_reason']) && $d['payment_failure_reason'] !== null ? (string) $d['payment_failure_reason'] : null;
        }
        $transaction = null;
        if (($status === 'succeeded' || ($payment['provider_checkout_id'] ?? null) === null) && ($payment['provider_client_txn_id'] ?? null) !== null) {
            $transaction = $this->transaction($config, (string) $payment['provider_client_txn_id']);
            if (($payment['provider_checkout_id'] ?? null) === null && $transaction !== null) {
                $status = match ($transaction['simple_status'] ?? '') {
                    'SUCCESSFUL', 'PAID_OUT' => 'succeeded',
                    'FAILED' => 'failed',
                    'CANCELLED' => 'cancelled',
                    default => 'pending',
                };
            }
        }

        return [
            'status' => $status,
            'reason' => $status === 'failed' || $status === 'cancelled' ? ($reason ?? 'Betaling niet gelukt op de terminal.') : null,
            'transaction_id' => $transaction !== null && isset($transaction['id']) ? (string) $transaction['id'] : null,
            'reference' => $transaction !== null && isset($transaction['transaction_code']) ? mb_substr((string) $transaction['transaction_code'], 0, 40) : null,
        ];
    }

    public function terminate(array $config, string $externalId, array $payment = []): void
    {
        $this->call($config, 'POST', $this->merchant($config) . '/readers/' . rawurlencode($externalId) . '/terminate', []);
    }

    public function refund(array $config, string $transactionId, int $amountCents): void
    {
        $this->call($config, 'POST', '/v1.0/merchants/' . rawurlencode((string) $config['merchant_code']) . '/payments/' . rawurlencode($transactionId) . '/refunds', ['amount' => $amountCents]);
    }

    // ---------------------------------------------------------------- intern

    /** @return array<string, mixed>|null */
    private function transaction(array $config, string $clientTransactionId): ?array
    {
        try {
            $r = $this->call($config, 'GET', '/v2.1/merchants/' . rawurlencode((string) $config['merchant_code']) . '/transactions?client_transaction_id=' . rawurlencode($clientTransactionId));
        } catch (ProviderException $e) {
            if ($e->httpStatus() === 404) {
                return null; // nog niet aangemaakt
            }
            throw $e;
        }

        return $r;
    }

    private function merchant(array $config): string
    {
        return '/v0.1/merchants/' . rawurlencode((string) ($config['merchant_code'] ?? ''));
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function call(array $config, string $method, string $path, ?array $body = null): array
    {
        if (($config['api_key'] ?? '') === '' || ($config['merchant_code'] ?? '') === '') {
            throw new ProviderException('provider_not_configured', 'SumUp is nog niet ingesteld (API-sleutel en merchant code in Beheer → Toestellen → Betaalterminal).');
        }
        $headers = ['Authorization' => 'Bearer ' . $config['api_key'], 'Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        try {
            $r = $this->http->request($method, rtrim((string) $config['base_url'], '/') . $path, $headers, $body !== null ? (string) json_encode($body, JSON_UNESCAPED_SLASHES) : null);
        } catch (TransportException $e) {
            throw new ProviderException('provider_unreachable', 'SumUp is niet bereikbaar. Controleer de internetverbinding en probeer opnieuw.');
        }
        $data = json_decode($r['body'], true);
        $data = is_array($data) ? $data : [];
        if ($r['status'] >= 200 && $r['status'] < 300) {
            return $data;
        }
        $detail = self::errorText($data);
        throw match (true) {
            $r['status'] === 401, $r['status'] === 403 => new ProviderException('provider_unauthorized', 'SumUp weigert de API-sleutel of de merchant code. Controleer ze in Beheer → Toestellen → Betaalterminal.', $r['status']),
            $r['status'] === 404 => new ProviderException('provider_not_found', 'SumUp kent deze terminal of betaling niet' . ($detail !== '' ? ': ' . $detail : '.'), 404),
            $r['status'] === 409, $r['status'] === 422 => new ProviderException('terminal_unavailable', 'De terminal kan nu niet betalen' . ($detail !== '' ? ': ' . $detail : ' (staat hij aan en online?).'), $r['status']),
            $r['status'] === 429 => new ProviderException('provider_busy', 'SumUp vraagt even te wachten. Probeer zo opnieuw.', 429),
            default => new ProviderException('provider_error', 'Fout bij SumUp (' . $r['status'] . ')' . ($detail !== '' ? ': ' . $detail : '.'), $r['status']),
        };
    }

    /** Leesbare foutboodschap uit een SumUp-antwoord, zonder geheimen; maximaal 150 tekens. */
    private static function errorText(array $data): string
    {
        $parts = [];
        foreach (['detail', 'message', 'title'] as $k) {
            if (isset($data[$k]) && is_string($data[$k])) {
                $parts[] = $data[$k];
                break;
            }
        }
        if (isset($data['errors']) && is_array($data['errors'])) {
            $e = $data['errors'];
            if (isset($e['detail']) && is_string($e['detail'])) {
                $parts[] = $e['detail'];
            }
        }

        return mb_substr(trim(implode(' ', array_unique($parts))), 0, 150);
    }

    /** @param array<string, mixed> $r @return array{external_id: string, name: string, status: string} */
    private static function reader(array $r): array
    {
        $status = (string) ($r['status'] ?? 'unknown');

        return [
            'external_id' => (string) ($r['id'] ?? ''),
            'name' => mb_substr((string) ($r['name'] ?? 'SumUp Solo'), 0, 60),
            'status' => in_array($status, ['unknown', 'processing', 'paired', 'expired'], true) ? $status : 'unknown',
        ];
    }
}
