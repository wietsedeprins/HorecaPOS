<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use DateTimeImmutable;

/**
 * Sprint 21A: een bestelling of afrekening die zonder internet op het toestel gebeurde en nu
 * doorgestuurd wordt. Gebeurd is gebeurd: wat de gewone kassa zou weigeren (uitverkocht, prijs
 * intussen anders, geen recht meer, lade dicht), wordt toch geboekt en als markering bewaard.
 * Alleen wat niet geboekt kán worden, faalt (zie OfflineSyncService).
 */
final class OfflineContext
{
    /** Bestellingen ouder dan dit gaan niet meer naar de keuken (beslissing 21-4). */
    public const KITCHEN_FRESH_SECONDS = 900;

    /** @var list<array{kind: string, details: array<string, mixed>}> */
    private array $flags = [];

    public function __construct(
        public readonly DateTimeImmutable $occurredAt,
        public readonly string $businessDate,
        public readonly bool $kitchenFresh,
        public readonly ?string $offlineRef = null,
    ) {
    }

    /** @param array<string, mixed> $details */
    public function flag(string $kind, array $details = []): void
    {
        $this->flags[] = ['kind' => $kind, 'details' => $details];
    }

    /** Markeringen van een hulpstap (bv. de kopie bij een dubbele betaling) overnemen. */
    public function absorb(self $other): void
    {
        foreach ($other->flags as $f) {
            $this->flags[] = $f;
        }
    }

    /** @return list<array{kind: string, details: array<string, mixed>}> */
    public function flags(): array
    {
        return $this->flags;
    }

    /** @return list<string> */
    public function kinds(): array
    {
        return array_values(array_unique(array_column($this->flags, 'kind')));
    }
}
