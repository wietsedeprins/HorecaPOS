<?php

declare(strict_types=1);

namespace App\Modules\Fiscal;

/** Modus "none": HorecaPOS berekent de btw zelf; het ticket is geen geldig btw-kasticket. */
final class NoFiscalDevice implements FiscalDevice
{
    public const DISCLAIMER = 'GEEN GELDIG BTW-KASTICKET — HorecaPOS is (nog) niet GKS-gecertificeerd';

    public function mode(): string
    {
        return 'none';
    }

    public function register(array $ticketPayload): ?array
    {
        return null;
    }

    public function disclaimer(): ?string
    {
        return self::DISCLAIMER;
    }
}
