<?php

declare(strict_types=1);

namespace App\Services\Mollie;

use App\Services\Http\HttpTransport;
use App\Services\Http\TransportException;

/**
 * Mollie API v2 via HTTPS (zonder SDK). Paden en velden volgens de officiële SDK @mollie/api-client 4.6.0:
 * - POST   payments {amount: {currency, value "12.50"}, description, method, terminalId, customerId, sequenceType, redirectUrl, webhookUrl, metadata}
 * - GET    payments/{id}            → {id, status: open|pending|authorized|paid|failed|canceled|expired, isCancelable, details, customerId, mandateId, subscriptionId, _links.checkout.href}
 * - DELETE payments/{id}            (annuleren zolang isCancelable)
 * - POST   payments/{id}/refunds {amount, description}
 * - GET    terminals, terminals/{id} → {id, description, status: pending|active|inactive, brand, model, serialNumber}
 * - POST   customers {name, email}; GET customers/{id}/mandates; POST/DELETE customers/{id}/subscriptions[/{id}]
 * Authenticatie: "Authorization: Bearer test_…/live_…". Herhaalbare aanmaak met "Idempotency-Key".
 */
final class MollieClient
{
    public const BASE_URL = 'https://api.mollie.com/v2/';

    public function __construct(private HttpTransport $http)
    {
    }

    /** "12.50" uit 1250 cent. */
    public static function amount(int $cents): array
    {
        return ['currency' => 'EUR', 'value' => sprintf('%d.%02d', intdiv($cents, 100), $cents % 100)];
    }

    /** 1250 uit {"value": "12.50"}. */
    public static function cents(mixed $amount): int
    {
        $v = is_array($amount) ? (string) ($amount['value'] ?? '0') : '0';

        return (int) round(((float) $v) * 100);
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     * @throws MollieException
     */
    public function call(string $apiKey, string $method, string $path, ?array $body = null, ?string $idempotencyKey = null, string $baseUrl = self::BASE_URL): array
    {
        if (!preg_match('/^(test|live)_[A-Za-z0-9]{20,}$/', $apiKey)) {
            throw new MollieException('mollie_not_configured', 'Mollie is nog niet ingesteld (API-sleutel die begint met test_ of live_).');
        }
        $headers = ['Authorization' => 'Bearer ' . $apiKey, 'Accept' => 'application/json'];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        try {
            $r = $this->http->request($method, rtrim($baseUrl, '/') . '/' . ltrim($path, '/'), $headers, $body !== null ? (string) json_encode($body, JSON_UNESCAPED_SLASHES) : null);
        } catch (TransportException) {
            throw new MollieException('mollie_unreachable', 'Mollie is niet bereikbaar. Controleer de internetverbinding en probeer opnieuw.');
        }
        $data = json_decode($r['body'], true);
        $data = is_array($data) ? $data : [];
        if ($r['status'] >= 200 && $r['status'] < 300) {
            return $data;
        }
        $detail = isset($data['detail']) && is_string($data['detail']) ? mb_substr($data['detail'], 0, 150) : '';
        throw match (true) {
            $r['status'] === 401, $r['status'] === 403 => new MollieException('mollie_unauthorized', 'Mollie weigert de API-sleutel. Controleer hem.', $r['status']),
            $r['status'] === 404 => new MollieException('mollie_not_found', 'Mollie kent dit niet' . ($detail !== '' ? ': ' . $detail : '.'), 404),
            $r['status'] === 422 => new MollieException('mollie_invalid', 'Mollie weigert de opdracht' . ($detail !== '' ? ': ' . $detail : '.'), 422),
            $r['status'] === 429 => new MollieException('mollie_busy', 'Mollie vraagt even te wachten. Probeer zo opnieuw.', 429),
            default => new MollieException('mollie_error', 'Fout bij Mollie (' . $r['status'] . ')' . ($detail !== '' ? ': ' . $detail : '.'), $r['status']),
        };
    }
}
