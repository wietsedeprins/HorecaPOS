<?php

declare(strict_types=1);

namespace App\Modules\Analytics;

/** CSV voor Excel in België (I5): puntkomma, decimale komma, UTF-8 met BOM, geen formules. */
final class Csv
{
    /** @param list<list<string|int|float|null>> $rows */
    public static function build(array $rows): string
    {
        $out = "\xEF\xBB\xBF";
        foreach ($rows as $r) {
            $out .= implode(';', array_map([self::class, 'cell'], $r)) . "\r\n";
        }

        return $out;
    }

    /** Eurocent → "12,50" (zonder duizendtalteken, met minteken). */
    public static function eur(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . ',' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Duizendsten → "1,5" (hoeveelheden voorraad). */
    public static function qty(int $milli): string
    {
        $s = rtrim(rtrim(number_format($milli / 1000, 3, ',', ''), '0'), ',');

        return $s === '-0' ? '0' : $s;
    }

    private static function cell(string|int|float|null $v): string
    {
        $v = (string) $v;
        if (preg_match('/^[=+\-@\t\r]/', $v) && !preg_match('/^-?\d+(,\d+)?$/', $v)) {
            $v = "'" . $v; // geen formules in Excel (CSV-injectie)
        }

        return preg_match('/[;"\r\n]/', $v) ? '"' . str_replace('"', '""', $v) . '"' : $v;
    }
}
