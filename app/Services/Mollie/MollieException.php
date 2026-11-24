<?php

declare(strict_types=1);

namespace App\Services\Mollie;

use RuntimeException;

/** Fout van de Mollie-API, met een code en een boodschap die een gebruiker mag zien (zonder geheimen). */
final class MollieException extends RuntimeException
{
    public function __construct(private string $errorCode, string $message, private int $httpStatus = 0)
    {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}
