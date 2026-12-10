<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Http\JsonResponse;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Core\Session\ArraySessionStore;
use Closure;

/**
 * Simuleert één client (browser of kassatoestel): eigen sessie, eigen cookies, eigen IP.
 * Elk verzoek krijgt een nieuwe applicatie-instantie, net als een PHP-request in productie.
 */
final class TestClient
{
    public ArraySessionStore $session;

    /** @var array<string, string> */
    public array $cookies = [];

    private ?string $csrf = null;

    public ?Response $last = null;

    /** @param Closure(ArraySessionStore): \App\Core\Application $appFactory */
    /** @var array<string, string> extra koppen bij elke aanvraag (bv. X-Offline-Pending) */
    public array $headers = [];

    public function __construct(private Closure $appFactory, public string $ip = '198.51.100.10')
    {
        $this->session = new ArraySessionStore();
    }

    /** @param array<string, mixed> $body @return array<string, mixed>|null */
    public function json(string $method, string $path, array $body = [], bool $withCsrf = true): ?array
    {
        $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json'] + $this->headers;
        if ($method !== 'GET' && $withCsrf) {
            $headers['X-CSRF-Token'] = $this->csrfToken();
        }
        [$path, $query] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($query, $queryArray);
        $request = new Request($method, $path, $queryArray, $body, $headers, $this->cookies, ['REMOTE_ADDR' => $this->ip, 'HTTPS' => 'on']);

        $response = ($this->appFactory)($this->session)->handle($request);
        $this->last = $response;
        foreach ($response->cookies() as $name => $cookie) {
            if ($cookie['value'] === '' || ($cookie['options']['expires'] ?? 0) === 1) {
                unset($this->cookies[$name]);
            } else {
                $this->cookies[$name] = $cookie['value'];
            }
        }
        $decoded = $response->content() !== '' ? json_decode($response->content(), true) : null;
        if (is_array($decoded) && isset($decoded['data']['csrf_token'])) {
            $this->csrf = $decoded['data']['csrf_token'];
        }

        return $decoded;
    }

    public function status(): int
    {
        return $this->last?->status() ?? 0;
    }

    public function csrfToken(): string
    {
        if ($this->csrf === null) {
            $data = $this->json('GET', '/api/v1/auth/csrf');
            $this->csrf = (string) $data['data']['csrf_token'];
        }

        return $this->csrf;
    }

    public function forgetCsrf(): void
    {
        $this->csrf = null;
    }
}
