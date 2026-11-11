<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Minimale .env-lezer zonder externe afhankelijkheden.
 *
 * - Echte omgevingsvariabelen (getenv/$_ENV/$_SERVER) hebben voorrang op .env.
 * - Ondersteunt KEY=value, KEY="value met spaties", KEY='letterlijk' en # commentaar.
 * - Voert geen variabele-substitutie of shell-expansie uit (bewust: voorspelbaar en veilig).
 */
final class Env
{
    /** @var array<string, string> */
    private static array $values = [];

    public static function load(string $file): void
    {
        if (!is_file($file) || !is_readable($file)) {
            return;
        }

        foreach (self::parse((string) file_get_contents($file)) as $key => $value) {
            if (self::fromEnvironment($key) !== null) {
                continue; // echte omgeving wint
            }
            self::$values[$key] = $value;
        }
    }

    /**
     * @return array<string, string>
     */
    public static function parse(string $contents): array
    {
        $result = [];
        $lines = preg_split('/\R/', $contents) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (str_starts_with($line, 'export ')) {
                $line = trim(substr($line, 7));
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($line, 0, $pos));
            if (!preg_match('/^[A-Z_][A-Z0-9_]*$/i', $key)) {
                continue;
            }
            $result[$key] = self::parseValue(trim(substr($line, $pos + 1)));
        }

        return $result;
    }

    private static function parseValue(string $raw): string
    {
        if ($raw === '') {
            return '';
        }
        $quote = $raw[0];
        if (($quote === '"' || $quote === "'") && strlen($raw) >= 2) {
            $end = strpos($raw, $quote, 1);
            if ($end !== false) {
                $value = substr($raw, 1, $end - 1);
                return $quote === '"'
                    ? str_replace(['\\n', '\\"', '\\\\'], ["\n", '"', '\\'], $value)
                    : $value;
            }
        }
        // Inline commentaar alleen na whitespace: KEY=abc # commentaar
        $hash = strpos($raw, ' #');
        if ($hash !== false) {
            $raw = substr($raw, 0, $hash);
        }

        return trim($raw);
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::fromEnvironment($key) ?? (self::$values[$key] ?? null);
        if ($value === null) {
            return $default;
        }

        return match (strtolower($value)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            'empty', '(empty)' => '',
            default => $value,
        };
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key, $default);
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public static function int(string $key, int $default = 0): int
    {
        $value = self::get($key);

        return is_numeric($value) ? (int) $value : $default;
    }

    /** Alleen bedoeld voor tests. */
    public static function reset(): void
    {
        self::$values = [];
    }

    private static function fromEnvironment(string $key): ?string
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($value === false || $value === null || is_array($value)) {
            return null;
        }

        return (string) $value;
    }
}
