<?php

declare(strict_types=1);

namespace App\Core\Http;

class Response
{
    /** @var array<string, string> */
    protected array $headers = [];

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

    public function send(): void
    {
        if (!headers_sent()) {
            header_remove('X-Powered-By'); // geen PHP-versie lekken
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }
        echo $this->content;
    }

    private function normalizeName(string $name): string
    {
        return str_replace(' ', '-', ucwords(strtolower(str_replace('-', ' ', $name))));
    }
}
