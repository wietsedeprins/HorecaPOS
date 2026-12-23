<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

/**
 * Sprint 26: de prijs van een menu verdelen over de onderdelen, in verhouding tot hun gewone
 * prijs (zo krijgt elk onderdeel zijn deel van de korting, met zijn eigen btw-tarief). De rest
 * na het afronden gaat naar de grootste restjes, bij gelijkheid naar het eerste onderdeel.
 *
 * Dezelfde berekening staat in resources/js/kassa.js (menuAllocate, voor de prijs zonder internet): wijzig ze samen.
 */
final class MenuMath
{
    /**
     * @param list<int> $bases gewone prijs per onderdeel (per stuk)
     * @return list<int> deel van de menuprijs per onderdeel; de som is altijd $price
     */
    public static function allocate(int $price, array $bases): array
    {
        if ($bases === []) {
            return [];
        }
        $total = array_sum($bases);
        if ($total <= 0) {
            // Alles gratis gewoonlijk: de menuprijs op het eerste onderdeel.
            $out = array_fill(0, count($bases), 0);
            $out[0] = $price;

            return $out;
        }
        $parts = [];
        $rest = [];
        foreach ($bases as $i => $w) {
            $parts[$i] = intdiv($price * $w, $total);
            $rest[] = ['i' => $i, 'r' => ($price * $w) % $total];
        }
        usort($rest, static fn (array $a, array $b): int => [$b['r'], $a['i']] <=> [$a['r'], $b['i']]);
        $left = $price - array_sum($parts);
        for ($k = 0; $k < $left; $k++) {
            $parts[$rest[$k % count($rest)]['i']]++;
        }

        return array_values($parts);
    }
}
