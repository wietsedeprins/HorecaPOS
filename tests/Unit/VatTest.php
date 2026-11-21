<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Catalog\Vat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VatTest extends TestCase
{
    /** @return array<string, array{int, int, int}> bruto, tarief (bp), verwachte btw */
    public static function cases(): array
    {
        return [
            '3,50 aan 21 %' => [350, 2100, 61],    // 350 × 21/121 = 60,74 → 61
            '12,00 aan 12 %' => [1200, 1200, 129], // 128,57 → 129
            '8,50 aan 6 %' => [850, 600, 48],      // 48,11 → 48
            '0,05 aan 21 %' => [5, 2100, 1],       // 0,87 → 1
            'nultarief' => [999, 0, 0],
            'gratis' => [0, 2100, 0],
            'half naar boven' => [121, 2100, 21],  // exact 21,0
            'grote som' => [100_000_000, 2100, 17_355_372], // 17 355 371,9 → …372
        ];
    }

    #[DataProvider('cases')]
    public function testVatFromGross(int $gross, int $rate, int $expected): void
    {
        self::assertSame($expected, Vat::fromGross($gross, $rate));
    }

    public function testNetPlusVatEqualsGross(): void
    {
        for ($gross = 0; $gross <= 5000; $gross += 7) {
            foreach ([0, 600, 1200, 2100] as $rate) {
                $vat = Vat::fromGross($gross, $rate);
                $exact = $gross * $rate / (10000 + $rate);
                self::assertLessThanOrEqual(0.5, abs($vat - $exact), "$gross @ $rate");
            }
        }
    }

    public function testParseEuro(): void
    {
        foreach (['3,50' => 350, '3.5' => 350, '3' => 300, '€ 12,05' => 1205, '0,99' => 99, '1234567' => 123456700] as $in => $cents) {
            self::assertSame($cents, Vat::parseEuro((string) $in), (string) $in);
        }
        foreach (['', 'drie', '3,505', '-1', '1.000,00', '12345678'] as $bad) {
            self::assertNull(Vat::parseEuro($bad), $bad);
        }
    }
}
