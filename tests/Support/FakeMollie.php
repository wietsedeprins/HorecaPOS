<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\Http\HttpTransport;
use App\Services\Http\TransportException;

/**
 * Nagebootste Mollie API v2 (paden en velden zoals in de officiële SDK @mollie/api-client 4.6.0):
 * terminals, betalingen (point of sale, first, recurring), terugbetalingen, klanten, mandaten en
 * abonnementen. Tests sturen de uitkomst met pay()/fail()/recurring().
 */
final class FakeMollie implements HttpTransport
{
    public string $apiKey = 'test_abcdefghijklmnopqrstuvwxyz1234';
    /** @var list<array{method: string, path: string, headers: array<string, string>, body: ?array<string, mixed>}> */
    public array $requests = [];
    /** @var array<string, array<string, mixed>> */
    public array $terminals = [];
    /** @var array<string, array<string, mixed>> */
    public array $payments = [];
    /** @var array<string, array<string, mixed>> */
    public array $customers = [];
    /** @var array<string, list<array<string, mixed>>> */
    public array $mandates = [];
    /** @var array<string, array<string, mixed>> */
    public array $subscriptions = [];
    /** @var list<array{payment: string, amount: string}> */
    public array $refunds = [];
    /** @var array<string, array{status: int, body: string}> */
    private array $idempotent = [];
    public bool $down = false;
    private int $seq = 0;

    public function __construct()
    {
        $this->terminals['term_TestToog123'] = ['resource' => 'terminal', 'id' => 'term_TestToog123', 'mode' => 'test', 'description' => 'Toog', 'status' => 'active', 'brand' => 'PAX', 'model' => 'A35', 'serialNumber' => '1234567890', 'currency' => 'EUR'];
        $this->terminals['term_Inactief999'] = ['resource' => 'terminal', 'id' => 'term_Inactief999', 'mode' => 'test', 'description' => 'Oud', 'status' => 'inactive', 'brand' => 'PAX', 'model' => 'A920'];
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeoutSeconds = 8): array
    {
        if ($this->down) {
            throw new TransportException('down');
        }
        $parts = parse_url($url);
        $path = preg_replace('#^/v2/#', '', (string) ($parts['path'] ?? '')) ?? '';
        $json = $body !== null ? json_decode($body, true) : null;
        $this->requests[] = ['method' => $method, 'path' => $path, 'headers' => $headers, 'body' => $json];
        if (($headers['Authorization'] ?? '') !== 'Bearer ' . $this->apiKey) {
            return self::json(401, ['status' => 401, 'title' => 'Unauthorized Request', 'detail' => 'Missing authentication, or failed to authenticate']);
        }
        $key = $headers['Idempotency-Key'] ?? null;
        if ($key !== null && isset($this->idempotent[$key])) {
            return $this->idempotent[$key];
        }
        $r = $this->route($method, $path, is_array($json) ? $json : []);
        if ($key !== null && $r['status'] < 300) {
            $this->idempotent[$key] = $r;
        }

        return $r;
    }

    /** Betaling geslaagd (bv. kaart aangeboden op de terminal of betaald in de checkout). */
    public function pay(string $id): void
    {
        $p = &$this->payments[$id];
        $p['status'] = 'paid';
        $p['paidAt'] = gmdate('c');
        $p['isCancelable'] = false;
        if (($p['method'] ?? null) === 'pointofsale') {
            $p['details'] = ['terminalId' => $p['details']['terminalId'], 'cardNumber' => '4242', 'maskedNumber' => '424242******4242'];
        }
        if (($p['sequenceType'] ?? '') === 'first' && isset($p['customerId'])) {
            $mandate = 'mdt_' . $this->next();
            $this->mandates[$p['customerId']][] = ['resource' => 'mandate', 'id' => $mandate, 'status' => 'valid', 'method' => 'directdebit'];
            $p['mandateId'] = $mandate;
        }
        unset($p);
    }

    public function fail(string $id, string $status = 'failed'): void
    {
        $this->payments[$id]['status'] = $status;
        $this->payments[$id]['isCancelable'] = false;
    }

    /** Mollie maakt een betaling voor een abonnement aan (zoals elke maand). @return string betaling-id */
    public function recurring(string $subscriptionId, string $status = 'paid'): string
    {
        $s = $this->subscriptions[$subscriptionId];
        $id = 'tr_' . $this->next();
        $this->payments[$id] = ['resource' => 'payment', 'id' => $id, 'mode' => 'test', 'status' => $status, 'amount' => $s['amount'], 'description' => $s['description'],
            'sequenceType' => 'recurring', 'customerId' => $s['customerId'], 'mandateId' => $s['mandateId'] ?? null, 'subscriptionId' => $subscriptionId, 'isCancelable' => false,
            'paidAt' => $status === 'paid' ? gmdate('c') : null, 'metadata' => $s['metadata'] ?? null];

        return $id;
    }

    public function lastPaymentId(): string
    {
        return (string) array_key_last($this->payments);
    }

    /** @param array<string, mixed> $b @return array{status: int, body: string} */
    private function route(string $method, string $path, array $b): array
    {
        if ($method === 'GET' && preg_match('#^terminals(\?.*)?$#', $path)) {
            return self::json(200, ['count' => count($this->terminals), '_embedded' => ['terminals' => array_values($this->terminals)]]);
        }
        if ($method === 'GET' && preg_match('#^terminals/([^/?]+)$#', $path, $m)) {
            return isset($this->terminals[$m[1]]) ? self::json(200, $this->terminals[$m[1]]) : self::json(404, ['status' => 404, 'detail' => 'No terminal exists with token ' . $m[1] . '.']);
        }
        if ($method === 'POST' && $path === 'payments') {
            if (!isset($b['amount']['value'], $b['amount']['currency'], $b['description'])) {
                return self::json(422, ['status' => 422, 'detail' => 'The amount is required']);
            }
            if (($b['method'] ?? null) === 'pointofsale') {
                $t = $this->terminals[$b['terminalId'] ?? ''] ?? null;
                if ($t === null || $t['status'] !== 'active') {
                    return self::json(422, ['status' => 422, 'detail' => 'The terminal is not active']);
                }
            }
            $id = 'tr_' . $this->next();
            $p = ['resource' => 'payment', 'id' => $id, 'mode' => 'test', 'status' => 'open', 'isCancelable' => true, 'amount' => $b['amount'], 'description' => $b['description'],
                'method' => $b['method'] ?? null, 'sequenceType' => $b['sequenceType'] ?? 'oneoff', 'customerId' => $b['customerId'] ?? null, 'metadata' => $b['metadata'] ?? null,
                'webhookUrl' => $b['webhookUrl'] ?? null, 'redirectUrl' => $b['redirectUrl'] ?? null,
                'details' => ($b['method'] ?? null) === 'pointofsale' ? ['terminalId' => $b['terminalId']] : null,
                '_links' => ['checkout' => ($b['method'] ?? null) === 'pointofsale' ? null : ['href' => 'https://www.mollie.com/checkout/test-mode?method=bancontact&token=' . $id, 'type' => 'text/html']]];
            $this->payments[$id] = $p;

            return self::json(201, $p);
        }
        if (preg_match('#^payments/([^/]+)$#', $path, $m)) {
            $p = $this->payments[$m[1]] ?? null;
            if ($p === null) {
                return self::json(404, ['status' => 404, 'detail' => 'No payment exists with token ' . $m[1] . '.']);
            }
            if ($method === 'GET') {
                return self::json(200, $p);
            }
            if ($method === 'DELETE') {
                if (!$p['isCancelable']) {
                    return self::json(422, ['status' => 422, 'detail' => 'The payment cannot be canceled']);
                }
                $this->payments[$m[1]]['status'] = 'canceled';
                $this->payments[$m[1]]['isCancelable'] = false;

                return self::json(200, $this->payments[$m[1]]);
            }
        }
        if ($method === 'POST' && preg_match('#^payments/([^/]+)/refunds$#', $path, $m)) {
            if (($this->payments[$m[1]]['status'] ?? '') !== 'paid') {
                return self::json(422, ['status' => 422, 'detail' => 'The payment is not refundable']);
            }
            $this->refunds[] = ['payment' => $m[1], 'amount' => (string) $b['amount']['value']];

            return self::json(201, ['resource' => 'refund', 'id' => 're_' . $this->next(), 'amount' => $b['amount'], 'status' => 'pending', 'paymentId' => $m[1]]);
        }
        if ($method === 'POST' && $path === 'customers') {
            $id = 'cst_' . $this->next();
            $this->customers[$id] = ['resource' => 'customer', 'id' => $id, 'name' => $b['name'] ?? null, 'email' => $b['email'] ?? null, 'metadata' => $b['metadata'] ?? null];

            return self::json(201, $this->customers[$id]);
        }
        if ($method === 'GET' && preg_match('#^customers/([^/]+)/mandates#', $path, $m)) {
            return self::json(200, ['count' => count($this->mandates[$m[1]] ?? []), '_embedded' => ['mandates' => $this->mandates[$m[1]] ?? []]]);
        }
        if ($method === 'POST' && preg_match('#^customers/([^/]+)/subscriptions$#', $path, $m)) {
            if (($this->mandates[$m[1]] ?? []) === []) {
                return self::json(422, ['status' => 422, 'detail' => 'The customer has no valid mandates']);
            }
            $id = 'sub_' . $this->next();
            $this->subscriptions[$id] = ['resource' => 'subscription', 'id' => $id, 'status' => 'active', 'amount' => $b['amount'], 'interval' => $b['interval'],
                'startDate' => $b['startDate'] ?? null, 'description' => $b['description'], 'webhookUrl' => $b['webhookUrl'] ?? null, 'customerId' => $m[1],
                'mandateId' => $this->mandates[$m[1]][0]['id'], 'metadata' => $b['metadata'] ?? null];

            return self::json(201, $this->subscriptions[$id]);
        }
        if ($method === 'PATCH' && preg_match('#^customers/([^/]+)/subscriptions/([^/]+)$#', $path, $m)) {
            if (!isset($this->subscriptions[$m[2]]) || $this->subscriptions[$m[2]]['status'] === 'canceled') {
                return self::json(404, ['status' => 404, 'title' => 'Not Found', 'detail' => 'No subscription exists with token ' . $m[2] . '.']);
            }
            $this->subscriptions[$m[2]] = array_merge($this->subscriptions[$m[2]], array_intersect_key($b, array_flip(['webhookUrl', 'description', 'amount', 'interval', 'startDate', 'metadata'])));

            return self::json(200, $this->subscriptions[$m[2]]);
        }
        if ($method === 'DELETE' && preg_match('#^customers/([^/]+)/subscriptions/([^/]+)$#', $path, $m)) {
            if (!isset($this->subscriptions[$m[2]])) {
                return self::json(404, ['status' => 404, 'detail' => 'Not found']);
            }
            $this->subscriptions[$m[2]]['status'] = 'canceled';

            return self::json(200, $this->subscriptions[$m[2]]);
        }

        return self::json(404, ['status' => 404, 'detail' => 'Unknown route ' . $method . ' ' . $path]);
    }

    private function next(): string
    {
        return 'T' . str_pad((string) ++$this->seq, 8, '0', STR_PAD_LEFT);
    }

    /** @return array{status: int, body: string} */
    private static function json(int $status, array $data): array
    {
        return ['status' => $status, 'body' => (string) json_encode($data)];
    }
}
