<?php

declare(strict_types=1);

namespace App\Modules\Terminals;

/**
 * Een betaalaanbieder met terminals die via internet aan te sturen zijn (H1). $config bevat de
 * ontsleutelde instellingen van de aanbieder (merchant_code, api_key, affiliate_*, base_url).
 *
 * Statussen van een betaling: pending, succeeded, failed, cancelled.
 */
interface TerminalProvider
{
    /** @param array<string, mixed> $config @return array{external_id: string, name: string, status: string} */
    public function pair(array $config, string $pairingCode, string $name): array;

    /** @param array<string, mixed> $config @return list<array{external_id: string, name: string, status: string}> */
    public function readers(array $config): array;

    /** @param array<string, mixed> $config @return array{online: bool, state: ?string, battery: ?int} */
    public function readerStatus(array $config, string $externalId): array;

    /** @param array<string, mixed> $config */
    public function deleteReader(array $config, string $externalId): void;

    /**
     * Start een betaling op de terminal. $totalCents is inclusief fooi.
     *
     * @param array<string, mixed> $config
     * @return array{checkout_id: ?string, client_transaction_id: ?string}
     */
    public function startCheckout(array $config, string $externalId, int $totalCents, string $uuid, string $description, ?string $returnUrl): array;

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $payment rij uit POS_terminal_payments (checkout-id, client-transactie-id, aanmaak, bedrag)
     * @return array{status: string, reason: ?string, transaction_id: ?string, reference: ?string}
     */
    public function checkoutStatus(array $config, string $externalId, array $payment): array;

    /** @param array<string, mixed> $config @param array<string, mixed> $payment de lopende betaling (Mollie annuleert per betaling) */
    public function terminate(array $config, string $externalId, array $payment = []): void;

    /** @param array<string, mixed> $config */
    public function refund(array $config, string $transactionId, int $amountCents): void;
}
