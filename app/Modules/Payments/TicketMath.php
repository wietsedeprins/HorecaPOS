<?php

declare(strict_types=1);

namespace App\Modules\Payments;

use App\Modules\Catalog\Vat;
use InvalidArgumentException;

/**
 * Rekenwerk voor tickets in gehele eurocenten: kortingen, verdeling, cash-afronding en btw.
 */
final class TicketMath
{
    /**
     * Cash-afronding op 5 cent (E9): 1–2 cent naar beneden, 3–4 naar boven, 6–7 naar beneden, 8–9 naar boven.
     */
    public static function roundCash(int $cents): int
    {
        if ($cents < 0) {
            return -self::roundCash(-$cents);
        }

        return intdiv($cents + 2, 5) * 5;
    }

    /**
     * Korting op een bedrag: ['type' => 'percent', 'value' => 1–100] of ['type' => 'amount', 'value' => centen].
     *
     * @param array{type: string, value: int}|null $discount
     */
    public static function discountOn(int $gross, ?array $discount): int
    {
        if ($discount === null || $gross <= 0) {
            return 0;
        }
        $value = $discount['value'];
        if ($discount['type'] === 'percent') {
            if ($value < 0 || $value > 100) {
                throw new InvalidArgumentException('Percentage tussen 0 en 100.');
            }

            return intdiv(2 * $gross * $value + 100, 200); // half naar boven
        }
        if ($discount['type'] === 'amount') {
            if ($value < 0) {
                throw new InvalidArgumentException('Kortingsbedrag moet positief zijn.');
            }

            return min($value, $gross);
        }
        throw new InvalidArgumentException('Onbekend kortingstype.');
    }

    /**
     * Verdeelt $amount naar rato van $weights (grootste rest krijgt de restcenten; bij gelijke rest de
     * eerste). De som is exact $amount; geen deel is groter dan zijn gewicht als $amount <= som gewichten.
     *
     * @param list<int> $weights
     * @return list<int>
     */
    public static function distribute(int $amount, array $weights): array
    {
        $total = array_sum($weights);
        if ($weights === [] || $total <= 0 || $amount <= 0) {
            return array_fill(0, count($weights), 0);
        }
        $parts = [];
        $remainders = [];
        foreach ($weights as $i => $w) {
            $parts[$i] = intdiv($amount * $w, $total);
            $remainders[$i] = ($amount * $w) % $total;
        }
        $left = $amount - array_sum($parts);
        arsort($remainders, SORT_NUMERIC);
        // arsort is stabiel sinds PHP 8: bij gelijke rest blijft de oorspronkelijke volgorde.
        foreach (array_keys($remainders) as $i) {
            if ($left <= 0) {
                break;
            }
            $parts[$i]++;
            $left--;
        }

        return $parts;
    }

    /** Evenredig deel, half naar boven: round($total * $part / $whole). */
    public static function proportional(int $total, int $part, int $whole): int
    {
        if ($whole <= 0) {
            throw new InvalidArgumentException('Geheel moet positief zijn.');
        }

        return intdiv(2 * $total * $part + $whole, 2 * $whole);
    }

    /**
     * Btw per label en tarief op ticketniveau (E10).
     *
     * @param list<array{tax_label: string, tax_rate_basis_points: int, total_cents: int}> $lines
     * @return list<array{tax_label: string, tax_rate_basis_points: int, total_cents: int, net_cents: int, vat_cents: int}>
     */
    public static function vatBreakdown(array $lines): array
    {
        $groups = [];
        foreach ($lines as $l) {
            $key = $l['tax_label'] . '|' . $l['tax_rate_basis_points'];
            $groups[$key] ??= ['tax_label' => $l['tax_label'], 'tax_rate_basis_points' => $l['tax_rate_basis_points'], 'total_cents' => 0];
            $groups[$key]['total_cents'] += $l['total_cents'];
        }
        ksort($groups, SORT_STRING);
        $out = [];
        foreach ($groups as $g) {
            $vat = Vat::fromGross($g['total_cents'], $g['tax_rate_basis_points']);
            $out[] = $g + ['net_cents' => $g['total_cents'] - $vat, 'vat_cents' => $vat];
        }

        return $out;
    }
}
