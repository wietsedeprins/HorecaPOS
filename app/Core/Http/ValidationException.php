<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Ongeldige invoer (HTTP 422) met een boodschap per veld.
 */
final class ValidationException extends HttpException
{
    /** @param array<string, string> $errors veld => boodschap */
    public function __construct(private array $errors)
    {
        parent::__construct(422, 'validation_failed', 'De invoer is ongeldig.');
    }

    /** @return array<string, string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public static function field(string $field, string $message): self
    {
        return new self([$field => $message]);
    }
}
