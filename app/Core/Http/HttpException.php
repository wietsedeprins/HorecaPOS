<?php

declare(strict_types=1);

namespace App\Core\Http;

use RuntimeException;
use Throwable;

/**
 * Fout die bewust aan de client getoond mag worden (status + veilige boodschap).
 */
class HttpException extends RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        private int $status,
        private string $errorCode,
        string $message,
        private array $headers = [],
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function notFound(): self
    {
        return new self(404, 'not_found', 'De gevraagde resource bestaat niet.');
    }

    /** @param list<string> $allowed */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(405, 'method_not_allowed', 'Deze HTTP-methode is niet toegestaan.', ['Allow' => implode(', ', $allowed)]);
    }

    public static function forbidden(string $message = 'Geen toegang.'): self
    {
        return new self(403, 'forbidden', $message);
    }

    public static function unauthorized(): self
    {
        return new self(401, 'unauthenticated', 'Authenticatie vereist.');
    }

    public static function tooManyAttempts(int $retryAfterSeconds): self
    {
        $minutes = max(1, (int) ceil($retryAfterSeconds / 60));

        return new self(429, 'too_many_attempts', "Te veel pogingen. Probeer opnieuw over $minutes minuut/minuten.", ['Retry-After' => (string) max(1, $retryAfterSeconds)]);
    }

    public static function conflict(string $code, string $message): self
    {
        return new self(409, $code, $message);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }
}
