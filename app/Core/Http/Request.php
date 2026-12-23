<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Onveranderlijk HTTP-verzoek. Wordt één keer opgebouwd uit de PHP-superglobals.
 */
final class Request
{
    /** @var array<string, mixed> */
    private array $attributes = [];

    /**
     * @param array<string, mixed>  $query
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers  sleutels in kleine letters
     * @param array<string, string> $cookies
     * @param array<string, mixed>  $server
     */
    public function __construct(
        private string $method,
        private string $path,
        private array $query = [],
        private array $body = [],
        private array $headers = [],
        private array $cookies = [],
        private array $server = [],
        private string $rawBody = '',
    ) {
        $this->method = strtoupper($method);
        $this->path = self::normalizePath($path);
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    /** Sprint 18 (B1): grootste aanvraag (12 MB, zelfde als LimitRequestBody in public/.htaccess). */
    public const MAX_BODY_BYTES = 12582912;

    private bool $bodyTooLarge = false;

    public static function fromGlobals(string $basePath = ''): self
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');

        $basePath = '/' . trim($basePath, '/');
        if ($basePath !== '/' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, strlen($basePath)) ?: '/';
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                $headers[str_replace('_', '-', strtolower(substr((string) $key, 5)))] = (string) $value;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $key => $name) {
            if (isset($_SERVER[$key])) {
                $headers[$name] = (string) $_SERVER[$key];
            }
        }

        // Te grote aanvragen niet inlezen: anders vult één aanvraag het geheugen van het PHP-proces.
        $tooLarge = (int) ($headers['content-length'] ?? 0) > self::maxBodyBytes();
        $raw = '';
        if (!$tooLarge) {
            $in = fopen('php://input', 'rb');
            $raw = $in !== false ? (string) stream_get_contents($in, self::MAX_BODY_BYTES + 1) : '';
            if ($in !== false) {
                fclose($in);
            }
            $tooLarge = strlen($raw) > self::MAX_BODY_BYTES;
        }
        $body = $tooLarge ? [] : $_POST;
        if ($tooLarge) {
            $raw = '';
        } elseif ($raw !== '' && str_contains($headers['content-type'] ?? '', 'application/json')) {
            $decoded = json_decode($raw, true);
            $body = is_array($decoded) ? $decoded : [];
        }

        $request = new self($method, $path, $_GET, $body, $headers, $_COOKIE, $_SERVER, $raw);
        $request->bodyTooLarge = $tooLarge;

        return $request;
    }

    /** Sprint 18: true als de aanvraag groter was dan maxBodyBytes() (dan is de inhoud leeg). */
    public function bodyTooLarge(): bool
    {
        return $this->bodyTooLarge || (int) ($this->headers['content-length'] ?? 0) > self::maxBodyBytes();
    }

    /**
     * Grootste aanvaarde aanvraag: 12 MB, of minder als PHP's post_max_size lager staat (PHP gooit
     * een grotere inhoud dan stilzwijgend weg; beter meteen een duidelijke 413).
     */
    public static function maxBodyBytes(): int
    {
        $php = self::iniBytes((string) ini_get('post_max_size'));

        return $php > 0 ? min(self::MAX_BODY_BYTES, $php) : self::MAX_BODY_BYTES;
    }

    /** "8M" → 8388608; 0 of leeg = geen limiet. */
    public static function iniBytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || !preg_match('/^(\d+)\s*([kmg]?)$/i', $value, $m)) {
            return 0;
        }

        return (int) $m[1] * match (strtolower($m[2])) { 'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1 };
    }

    public static function normalizePath(string $path): string
    {
        $path = '/' . trim(rawurldecode($path), '/');

        return preg_replace('#/+#', '/', $path) ?? '/';
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function isApi(): bool
    {
        return $this->path === '/api' || str_starts_with($this->path, '/api/');
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->body;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function server(string $key, mixed $default = null): mixed
    {
        return $this->server[$key] ?? $default;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    public function wantsJson(): bool
    {
        return $this->isApi() || str_contains($this->header('accept', '') ?? '', 'application/json');
    }

    /**
     * HTTPS-detectie. X-Forwarded-Proto wordt enkel vertrouwd als $trustProxy true is en, als er een
     * lijst vertrouwde proxy's is ingesteld, het verzoek van zo'n proxy komt.
     */
    public function isSecure(bool $trustProxy = false): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if ((string) ($this->server['SERVER_PORT'] ?? '') === '443') {
            return true;
        }

        return $trustProxy
            && $this->fromTrustedProxy()
            && strtolower($this->header('x-forwarded-proto', '') ?? '') === 'https';
    }

    /**
     * Vaste lijst van proxy-adressen (IP of CIDR) waarvan doorgestuurde headers aanvaard worden.
     * Leeg = elk adres (oud gedrag, voor gedeelde hosting waar het proxy-adres niet vast ligt).
     *
     * @param list<string> $proxies
     */
    public static function setTrustedProxies(array $proxies): void
    {
        self::$trustedProxies = array_values(array_filter(array_map('trim', $proxies), static fn (string $p): bool => $p !== ''));
    }

    /** @var list<string> */
    private static array $trustedProxies = [];

    private function fromTrustedProxy(): bool
    {
        if (self::$trustedProxies === []) {
            return true;
        }

        return self::isTrustedAddress((string) ($this->server['REMOTE_ADDR'] ?? ''));
    }

    private static function isTrustedAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        foreach (self::$trustedProxies as $entry) {
            if (self::ipInRange($ip, $entry)) {
                return true;
            }
        }

        return false;
    }

    private static function ipInRange(string $ip, string $range): bool
    {
        [$subnet, $bits] = str_contains($range, '/') ? explode('/', $range, 2) : [$range, null];
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $max = strlen($ipBin) * 8;
        $bits = $bits === null ? $max : (ctype_digit($bits) ? (int) $bits : -1);
        if ($bits < 0 || $bits > $max) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }
        $rest = $bits % 8;
        if ($rest === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }

    /**
     * IP-adres van de client. X-Forwarded-For wordt alleen gebruikt als de proxy vertrouwd is.
     */
    public function ip(bool $trustProxy = false): string
    {
        if ($trustProxy && self::$trustedProxies === []) {
            $forwarded = trim(explode(',', (string) $this->header('x-forwarded-for', ''))[0]);
            if (filter_var($forwarded, FILTER_VALIDATE_IP) !== false) {
                return $forwarded;
            }
        } elseif ($trustProxy && $this->fromTrustedProxy()) {
            // Van rechts naar links: het eerste adres dat geen eigen proxy is, is de echte client.
            // Wat links daarvan staat kan de client zelf verzonnen hebben.
            $chain = array_reverse(array_map('trim', explode(',', (string) $this->header('x-forwarded-for', ''))));
            foreach ($chain as $hop) {
                if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                    break;
                }
                if (!self::isTrustedAddress($hop)) {
                    return $hop;
                }
            }
        }
        $remote = (string) ($this->server['REMOTE_ADDR'] ?? '');

        return filter_var($remote, FILTER_VALIDATE_IP) !== false ? $remote : '0.0.0.0';
    }

    public function withAttribute(string $name, mixed $value): self
    {
        $clone = clone $this;
        $clone->attributes[$name] = $value;

        return $clone;
    }

    public function attribute(string $name, mixed $default = null): mixed
    {
        return $this->attributes[$name] ?? $default;
    }
}
