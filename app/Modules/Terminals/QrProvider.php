<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

/**
 * Sprint 26: betalen met een QR-code op het scherm van de kiosk (zonder terminal). De klant scant
 * de code met zijn gsm en betaalt op de betaalpagina van de aanbieder. De status volgt zoals bij
 * een terminalbetaling (checkoutStatus, webhook).
 */
interface QrProvider
{
    /**
     * @param array<string, mixed> $config
     * @return array{checkout_id: string, url: string} url = wat in de QR-code staat
     */
    public function startQr(array $config, int $totalCents, string $uuid, string $description, ?string $webhookUrl, string $redirectUrl): array;
}
