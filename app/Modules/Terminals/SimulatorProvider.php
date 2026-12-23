<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

use App\Core\Clock\ClockInterface;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Oefenterminal (H1): geen echte aanbieder, geen geld. Een betaling lukt na 4 seconden, behalve:
 * - eindigt het bedrag op ,13 → geweigerd (om "mislukt" te oefenen);
 * - annuleren vóór die 4 seconden → geannuleerd.
 */
final class SimulatorProvider implements TerminalProvider, QrProvider
{
    public const DELAY_SECONDS = 4;

    public function __construct(private ClockInterface $clock)
    {
    }

    public function pair(array $config, string $pairingCode, string $name): array
    {
        return ['external_id' => 'sim-' . bin2hex(random_bytes(8)), 'name' => $name, 'status' => 'paired'];
    }

    public function readers(array $config): array
    {
        return [];
    }

    public function readerStatus(array $config, string $externalId): array
    {
        return ['online' => true, 'state' => 'IDLE', 'battery' => 100];
    }

    public function deleteReader(array $config, string $externalId): void
    {
    }

    public function startCheckout(array $config, string $externalId, int $totalCents, string $uuid, string $description, ?string $returnUrl): array
    {
        return ['checkout_id' => 'sim-' . $uuid, 'client_transaction_id' => 'sim-' . $uuid];
    }

    /** Sprint 26: oefen-QR. De code verwijst naar niets; de betaling lukt vanzelf na 4 seconden. */
    public function startQr(array $config, int $totalCents, string $uuid, string $description, ?string $webhookUrl, string $redirectUrl): array
    {
        return ['checkout_id' => 'sim-' . $uuid, 'url' => 'HorecaPOS oefen-QR ' . substr($uuid, 0, 8) . ' (er wordt niets betaald)'];
    }

    public function checkoutStatus(array $config, string $externalId, array $payment): array
    {
        $created = new DateTimeImmutable((string) $payment['created_at'], new DateTimeZone('UTC'));
        $elapsed = $this->clock->now()->getTimestamp() - $created->getTimestamp();
        if ($payment['cancel_requested_at'] !== null) {
            return ['status' => 'cancelled', 'reason' => 'Geannuleerd op de terminal (oefening).', 'transaction_id' => null, 'reference' => null];
        }
        if ($elapsed < self::DELAY_SECONDS) {
            return ['status' => 'pending', 'reason' => null, 'transaction_id' => null, 'reference' => null];
        }
        if ((int) $payment['amount_cents'] % 100 === 13) {
            return ['status' => 'failed', 'reason' => 'Kaart geweigerd (oefening: bedrag eindigt op ,13).', 'transaction_id' => null, 'reference' => null];
        }

        return ['status' => 'succeeded', 'reason' => null, 'transaction_id' => 'sim-' . $payment['id'], 'reference' => 'OEFEN-' . $payment['id']];
    }

    public function terminate(array $config, string $externalId, array $payment = []): void
    {
    }

    public function refund(array $config, string $transactionId, int $amountCents): void
    {
    }
}
