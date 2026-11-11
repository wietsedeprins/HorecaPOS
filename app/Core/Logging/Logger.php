<?php

declare(strict_types=1);

namespace App\Core\Logging;

use DateTimeImmutable;
use Stringable;
use Throwable;

/**
 * Eenvoudige bestandslogger (één JSON-regel per entry, dagelijks bestand).
 *
 * Privacy en beveiliging:
 * - context-sleutels die op geheimen of persoonsgegevens wijzen worden vervangen door "[REDACTED]";
 * - exceptions worden gelogd met klasse, boodschap, bestand en regel; zonder argumentwaarden;
 * - DSN-achtige strings met wachtwoord worden gemaskeerd.
 */
final class Logger
{
    public const LEVELS = ['debug' => 100, 'info' => 200, 'notice' => 250, 'warning' => 300, 'error' => 400, 'critical' => 500, 'alert' => 550, 'emergency' => 600];

    private const SENSITIVE_KEYS = [
        'password', 'passwd', 'pass', 'pwd', 'secret', 'token', 'api_key', 'apikey', 'key',
        'authorization', 'auth', 'cookie', 'session', 'pin', 'iban', 'card', 'pan', 'cvc', 'cvv',
        'email', 'phone', 'telefoon', 'rijksregisternummer', 'national_id', 'csrf', '_token',
    ];

    public function __construct(
        private string $directory,
        private string $minLevel = 'info',
        private string $channel = 'app',
        private int $retentionDays = 30,
    ) {
    }

    public function emergency(string|Stringable $message, array $context = []): void { $this->log('emergency', $message, $context); }
    public function alert(string|Stringable $message, array $context = []): void { $this->log('alert', $message, $context); }
    public function critical(string|Stringable $message, array $context = []): void { $this->log('critical', $message, $context); }
    public function error(string|Stringable $message, array $context = []): void { $this->log('error', $message, $context); }
    public function warning(string|Stringable $message, array $context = []): void { $this->log('warning', $message, $context); }
    public function notice(string|Stringable $message, array $context = []): void { $this->log('notice', $message, $context); }
    public function info(string|Stringable $message, array $context = []): void { $this->log('info', $message, $context); }
    public function debug(string|Stringable $message, array $context = []): void { $this->log('debug', $message, $context); }

    /** @param array<string, mixed> $context */
    public function log(string $level, string|Stringable $message, array $context = []): void
    {
        $level = strtolower($level);
        if ((self::LEVELS[$level] ?? 0) < (self::LEVELS[$this->minLevel] ?? 200)) {
            return;
        }

        $entry = [
            'time' => (new DateTimeImmutable())->format(DATE_RFC3339_EXTENDED),
            'level' => $level,
            'channel' => $this->channel,
            'message' => self::maskSecrets((string) $message),
            'context' => self::sanitize($context),
        ];

        $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . PHP_EOL;

        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0750, true);
        }
        $file = $this->directory . '/' . $this->channel . '-' . date('Y-m-d') . '.log';
        $isNewFile = !is_file($file);
        if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log('[horecapos] logbestand niet schrijfbaar; ' . $level . ': ' . $entry['message']);
            return;
        }
        if ($isNewFile) {
            // Geen cron op de hosting: opruimen gebeurt bij de eerste logregel van de dag.
            $this->prune();
        }
    }

    /**
     * Verwijdert logbestanden van dit kanaal die ouder zijn dan de bewaartermijn
     * (dataminimalisatie: logs kunnen IP-adressen bevatten). 0 = nooit verwijderen.
     */
    public function prune(?int $now = null): int
    {
        if ($this->retentionDays <= 0) {
            return 0;
        }
        $cutoff = date('Y-m-d', ($now ?? time()) - $this->retentionDays * 86400);
        $deleted = 0;
        foreach (glob($this->directory . '/' . $this->channel . '-*.log') ?: [] as $path) {
            if (preg_match('/-(\d{4}-\d{2}-\d{2})\.log$/', $path, $m) && strcmp($m[1], $cutoff) < 0 && @unlink($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @param array<mixed> $context
     * @return array<mixed>
     */
    public static function sanitize(array $context, int $depth = 0): array
    {
        if ($depth > 5) {
            return ['[MAX_DEPTH]'];
        }
        $clean = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $clean[$key] = '[REDACTED]';
                continue;
            }
            $clean[$key] = match (true) {
                $value instanceof Throwable => self::describeException($value),
                is_array($value) => self::sanitize($value, $depth + 1),
                is_object($value) => $value instanceof Stringable ? self::maskSecrets((string) $value) : '[object ' . $value::class . ']',
                is_string($value) => self::maskSecrets($value),
                is_resource($value) => '[resource]',
                default => $value,
            };
        }

        return $clean;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(str_replace(['-', ' '], '_', $key));
        foreach (self::SENSITIVE_KEYS as $sensitive) {
            if ($normalized === $sensitive || str_contains($normalized, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public static function describeException(Throwable $e): array
    {
        $data = [
            'class' => $e::class,
            'message' => self::maskSecrets($e->getMessage()),
            'code' => $e->getCode(),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            // Trace zonder argumentwaarden (die kunnen wachtwoorden of persoonsgegevens bevatten).
            'trace' => array_slice(array_map(
                static fn (array $f): string => ($f['class'] ?? '') . ($f['type'] ?? '') . ($f['function'] ?? '')
                    . (isset($f['file']) ? ' @ ' . $f['file'] . ':' . ($f['line'] ?? '?') : ''),
                $e->getTrace(),
            ), 0, 15),
        ];
        if ($e->getPrevious() !== null) {
            $data['previous'] = self::describeException($e->getPrevious());
        }

        return $data;
    }

    public static function maskSecrets(string $text): string
    {
        // user:password@host in URL's/DSN's
        $text = (string) preg_replace('#(://[^:/\s@]+:)[^@\s]+@#', '$1[REDACTED]@', $text);
        // password=..., pwd=..., token=... in DSN's of querystrings
        return (string) preg_replace('/\b(password|passwd|pwd|token|secret|api_key)=([^;&\s]+)/i', '$1=[REDACTED]', $text);
    }
}
