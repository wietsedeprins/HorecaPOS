<?php

declare(strict_types=1);

namespace App\Modules\Fiscal;

/**
 * Koppeling met een fiscale datamodule (GKS 2.0, beslissing E1). In GKS 2.0 berekent een
 * gecertificeerde FDM de btw en levert handtekening en QR-code; zolang HorecaPOS niet
 * gecertificeerd is, is alleen NoFiscalDevice (modus "none") beschikbaar.
 */
interface FiscalDevice
{
    public function mode(): string;

    /**
     * Registreert een ticket. Geeft null terug in modus "none"; een FDM-adapter geeft
     * ['reference' => ..., 'signature' => ..., 'qr' => ...] terug.
     *
     * @param array<string, mixed> $ticketPayload
     * @return array{reference: string, signature: string, qr: string}|null
     */
    public function register(array $ticketPayload): ?array;

    /** Verplichte vermelding op het ticket, of null. */
    public function disclaimer(): ?string;
}
