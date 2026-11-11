<?php

declare(strict_types=1);

namespace App\Core;

use Closure;

final class Route
{
    private string $regex;

    /** @var list<string> */
    private array $paramNames = [];

    /**
     * @param list<string>       $methods
     * @param list<class-string> $middleware
     */
    public function __construct(
        public readonly array $methods,
        public readonly string $path,
        public readonly Closure|array $handler,
        public array $middleware = [],
    ) {
        $this->regex = $this->compile($path);
    }

    /** @param list<class-string> $middleware */
    public function middleware(array $middleware): self
    {
        $this->middleware = array_values(array_merge($this->middleware, $middleware));

        return $this;
    }

    /** @return array<string, string>|null */
    public function matches(string $path): ?array
    {
        if (!preg_match($this->regex, $path, $m)) {
            return null;
        }
        $params = [];
        foreach ($this->paramNames as $name) {
            $params[$name] = $m[$name];
        }

        return $params;
    }

    private function compile(string $path): string
    {
        $pattern = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)(?::([^}]+))?\}/',
            function (array $m): string {
                $this->paramNames[] = $m[1];
                $constraint = $m[2] ?? '[^/]+';

                return '(?P<' . $m[1] . '>' . $constraint . ')';
            },
            $this->quoteStatic($path),
        );

        return '#^' . $pattern . '$#';
    }

    /** Escape alleen de statische delen, laat {param}-placeholders intact. */
    private function quoteStatic(string $path): string
    {
        $parts = preg_split('/(\{[^}]+\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $out = '';
        foreach ($parts as $part) {
            $out .= str_starts_with($part, '{') ? $part : preg_quote($part, '#');
        }

        return $out;
    }
}
