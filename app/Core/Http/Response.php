<?php

declare(strict_types=1);

namespace App\Core\Http;

class Response
{
    /** Statuscodes die niet in de HTTP-standaard staan en dus een eigen statusregel nodig hebben. */
    private const NON_STANDARD_REASONS = [419 => 'Page Expired'];

    /** @var array<string, string> */
    protected array $headers = [];

    /** @var array<string, array{value: string, options: array<string, mixed>}> */
    protected array $cookies = [];

    /** @param array<string, string> $headers */
    public function __construct(
        protected string $content = '',
        protected int $status = 200,
        array $headers = [],
    ) {
        foreach ($headers as $name => $value) {
            $this->setHeader($name, $value);
        }
        if (!$this->hasHeader('Content-Type')) {
            $this->setHeader('Content-Type', 'text/html; charset=UTF-8');
        }
    }

    public static function html(string $content, int $status = 200): self
    {
        return new self($content, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function content(): string
    {
        return $this->content;
    }

    public function setHeader(string $name, string $value): static
    {
        // Voorkom header injection.
        $this->headers[$this->normalizeName($name)] = str_replace(["\r", "\n"], '', $value);

        return $this;
    }

    public function hasHeader(string $name): bool
    {
        return isset($this->headers[$this->normalizeName($name)]);
    }

    public function header(string $name): ?string
    {
        return $this->headers[$this->normalizeName($name)] ?? null;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    /**
     * @param array{expires?: int, path?: string, secure?: bool, httponly?: bool, samesite?: string} $options
     */
    public function setCookie(string $name, string $value, array $options = []): static
    {
        $this->cookies[$name] = [
            'value' => $value,
            'options' => $options + ['expires' => 0, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'],
        ];

        return $this;
    }

    public function forgetCookie(string $name, bool $secure = true): static
    {
        return $this->setCookie($name, '', ['expires' => 1, 'secure' => $secure]);
    }

    /** @return array<string, array{value: string, options: array<string, mixed>}> */
    public function cookies(): array
    {
        return $this->cookies;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            header_remove('X-Powered-By'); // geen PHP-versie lekken
            if (isset(self::NON_STANDARD_REASONS[$this->status])) {
                // Apache (mod_php) kent 419 niet en maakt er anders een 500 van: statusregel zelf zetten.
                $protocol = isset($_SERVER['SERVER_PROTOCOL']) && is_string($_SERVER['SERVER_PROTOCOL']) && preg_match('#^HTTP/\d(\.\d)?$#', $_SERVER['SERVER_PROTOCOL']) ? $_SERVER['SERVER_PROTOCOL'] : 'HTTP/1.1';
                header($protocol . ' ' . $this->status . ' ' . self::NON_STANDARD_REASONS[$this->status], true, $this->status);
            } else {
                http_response_code($this->status);
            }
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
            foreach ($this->cookies as $name => $cookie) {
                setcookie($name, $cookie['value'], $cookie['options']);
            }
        }
        echo $this->content;
    }

    private function normalizeName(string $name): string
    {
        return str_replace(' ', '-', ucwords(strtolower(str_replace('-', ' ', $name))));
    }
}
