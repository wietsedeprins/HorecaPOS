<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Uniforme JSON-response voor de API.
 *
 * Succes:  {"data": ...}
 * Fout:    {"error": {"code": "not_found", "message": "...", "reference": "..."}}
 */
final class JsonResponse extends Response
{
    private const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @param array<string, string> $headers */
    public function __construct(mixed $payload, int $status = 200, array $headers = [])
    {
        parent::__construct(
            json_encode($payload, self::FLAGS),
            $status,
            ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store'] + $headers,
        );
    }

    public static function data(mixed $data, int $status = 200): self
    {
        return new self(['data' => $data], $status);
    }

    /** @param array<string, string> $fields */
    public static function error(string $code, string $message, int $status, ?string $reference = null, array $fields = []): self
    {
        $error = ['code' => $code, 'message' => $message];
        if ($reference !== null) {
            $error['reference'] = $reference;
        }
        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return new self(['error' => $error], $status);
    }

    public function decoded(): mixed
    {
        return json_decode($this->content, true, 512, JSON_THROW_ON_ERROR);
    }
}
