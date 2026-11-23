<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

use RuntimeException;

/** Fout van de betaalaanbieder, met een code en een boodschap die de bediening mag zien. */
final class ProviderException extends RuntimeException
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
