<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Http\HttpTransport;
use App\Services\Http\TransportException;

/**
 * Nagebootste SumUp Cloud API (paden en velden zoals in de officiële SDK). Houdt readers,
 * checkouts en terugbetalingen bij; tests sturen de uitkomst met de publieke velden.
 */
final class FakeSumUp implements HttpTransport
{
    /** @var list<array{method: string, path: string, headers: array<string, string>, body: ?array<string, mixed>}> */
    public array $requests = [];
    /** @var array<string, array<string, mixed>> */
    public array $readers = [];
    /** @var array<string, array<string, mixed>> checkout_id => checkout */
    public array $checkouts = [];
    /** @var list<array{transaction_id: string, amount: int}> */
    public array $refunds = [];
    public bool $online = true;
    public bool $down = false;
    public ?int $refundStatus = null;
    public string $apiKey = 'sup_sk_test_123';
    /** Sprint 10: verzoeken naar api.mollie.com gaan naar de nagebootste Mollie. */
    public ?HttpTransport $mollie = null;

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 8): array
    {
        if ($this->mollie !== null && (parse_url($url, PHP_URL_HOST) === 'api.mollie.com')) {
            return $this->mollie->request($method, $url, $headers, $body, $timeoutSeconds);
        }
        if ($this->down) {
            throw new TransportException('down');
        }
        $parts = parse_url($url);
        $path = (string) ($parts['path'] ?? '');
        parse_str((string) ($parts['query'] ?? ''), $query);
        $json = $body !== null ? json_decode($body, true) : null;
        $this->requests[] = ['method' => $method, 'path' => $path . (isset($parts['query']) ? '?' . $parts['query'] : ''), 'headers' => $headers, 'body' => $json];
        if (($headers['Authorization'] ?? '') !== 'Bearer ' . $this->apiKey) {
            return self::json(401, ['error_code' => 'NOT_AUTHORIZED', 'message' => 'Invalid token']);
        }
        if (!preg_match('#^/v[0-9.]+/merchants/(MC123)(/.*)?$#', $path, $m)) {
            return self::json(404, ['title' => 'Not found']);
        }
        $rest = $m[2] ?? '';

        if ($method === 'POST' && $rest === '/readers') {
            $id = 'rdr_' . str_pad((string) (count($this->readers) + 1), 26, '0', STR_PAD_LEFT);
            $this->readers[$id] = ['id' => $id, 'name' => $json['name'], 'status' => 'processing', 'device' => ['identifier' => 'S1', 'model' => 'solo']];

            return self::json(201, $this->readers[$id]);
        }
        if ($method === 'GET' && $rest === '/readers') {
            return self::json(200, ['items' => array_values($this->readers)]);
        }
        if (preg_match('#^/readers/([^/]+)(/.*)?$#', $rest, $r)) {
            $reader = $r[1];
            $sub = $r[2] ?? '';
            if (!isset($this->readers[$reader])) {
                return self::json(404, ['detail' => 'Reader not found']);
            }
            if ($method === 'DELETE' && $sub === '') {
                unset($this->readers[$reader]);

                return self::json(200, []);
            }
            if ($method === 'GET' && $sub === '/status') {
                return self::json(200, ['data' => ['status' => $this->online ? 'ONLINE' : 'OFFLINE', 'state' => 'IDLE', 'battery_level' => 87.5]]);
            }
            if ($method === 'POST' && $sub === '/checkout') {
                if (!$this->online) {
                    return self::json(422, ['errors' => ['type' => 'READER_OFFLINE', 'detail' => 'The device is offline.']]);
                }
                foreach ($this->checkouts as $c) {
                    if ($c['reader'] === $reader && $c['status'] === 'pending') {
                        return self::json(422, ['errors' => ['type' => 'READER_BUSY', 'detail' => 'Another checkout is in progress.']]);
                    }
                }
                $id = sprintf('%08x-0000-4000-8000-%012x', count($this->checkouts) + 1, count($this->checkouts) + 1);
                $this->checkouts[$id] = ['reader' => $reader, 'status' => 'pending', 'body' => $json, 'client_transaction_id' => 'ctx-' . $id,
                    'transaction_id' => 'txn-' . $id, 'transaction_code' => 'TC' . strtoupper(substr(md5($id), 0, 8)), 'failure' => null];

                return self::json(201, ['data' => ['checkout_id' => $id, 'client_transaction_id' => 'ctx-' . $id]]);
            }
            if ($method === 'GET' && preg_match('#^/checkout/(.+)$#', $sub, $c)) {
                $co = $this->checkouts[$c[1]] ?? null;
                if ($co === null) {
                    return self::json(404, ['detail' => 'Checkout not found']);
                }

                return self::json(200, ['data' => ['checkout_id' => $c[1], 'client_transaction_id' => $co['client_transaction_id'], 'status' => $co['status'],
                    'payment_failure_reason' => $co['failure'], 'total_amount' => $co['body']['total_amount']]]);
            }
            if ($method === 'POST' && $sub === '/terminate') {
                foreach ($this->checkouts as $id => $co) {
                    if ($co['reader'] === $reader && $co['status'] === 'pending') {
                        $this->checkouts[$id]['status'] = 'failed';
                        $this->checkouts[$id]['failure'] = 'Terminated';
                    }
                }

                return self::json(202, []);
            }
        }
        if ($method === 'GET' && $rest === '/transactions') {
            foreach ($this->checkouts as $co) {
                if ($co['client_transaction_id'] === ($query['client_transaction_id'] ?? '')) {
                    return self::json(200, ['id' => $co['transaction_id'], 'transaction_code' => $co['transaction_code'],
                        'simple_status' => ['successful' => 'SUCCESSFUL', 'failed' => 'FAILED', 'cancelled' => 'CANCELLED'][$co['status']] ?? 'PENDING']);
                }
            }

            return self::json(404, ['message' => 'Transaction not found']);
        }
        if ($method === 'POST' && preg_match('#^/payments/([^/]+)/refunds$#', $rest, $p)) {
            if ($this->refundStatus !== null) {
                return self::json($this->refundStatus, ['detail' => 'Refund not allowed']);
            }
            $this->refunds[] = ['transaction_id' => $p[1], 'amount' => (int) ($json['amount'] ?? 0)];

            return self::json(201, []);
        }

        return self::json(404, ['title' => 'Unknown endpoint ' . $method . ' ' . $rest]);
    }

    /** Laatste checkout (om de uitkomst te sturen). */
    public function lastCheckoutId(): string
    {
        return (string) array_key_last($this->checkouts);
    }

    /** @return array{status: int, body: string} */
    private static function json(int $status, array $body): array
    {
        return ['status' => $status, 'body' => (string) json_encode($body)];
    }
}
