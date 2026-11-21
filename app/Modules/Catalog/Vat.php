<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

/**
 * Btw-rekenwerk in gehele eurocenten (nooit floats).
 */
final class Vat
{
    public const LABELS = ['A', 'B', 'C', 'D'];

    /**
     * Btw-bedrag in een prijs inclusief btw: bruto × tarief / (1 + tarief), half naar boven afgerond.
     * Voorbeeld: 350 cent aan 21 % → 61 cent btw.
     */
    public static function fromGross(int $grossCents, int $rateBasisPoints): int
    {
        if ($grossCents < 0 || $rateBasisPoints < 0) {
            throw new \InvalidArgumentException('Bedrag en tarief moeten positief zijn.');
        }
        $denominator = 10000 + $rateBasisPoints;

        return intdiv(2 * $grossCents * $rateBasisPoints + $denominator, 2 * $denominator);
    }

    /** Euro-tekst ("3,50", "3.50", "3", "€ 12,5") naar centen; null bij ongeldige invoer. */
    public static function parseEuro(string $value): ?int
    {
        $value = trim(str_replace(['€', ' ', "\u{00A0}"], '', $value));
        if (!preg_match('/^(\d{1,7})(?:[.,](\d{1,2}))?$/', $value, $m)) {
            return null;
        }
        $decimals = str_pad($m[2] ?? '', 2, '0');

        return (int) $m[1] * 100 + (int) $decimals;
    }
}
