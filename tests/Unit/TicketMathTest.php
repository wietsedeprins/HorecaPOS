<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Fiscal\FiscalJournal;
use App\Modules\Payments\TicketMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TicketMathTest extends TestCase
{
    /** @return array<string, array{int, int}> */
    public static function cashCases(): array
    {
        return [
            '0' => [0, 0], '1 omlaag' => [1, 0], '2 omlaag' => [2, 0], '3 omhoog' => [3, 5], '4 omhoog' => [4, 5], '5 blijft' => [5, 5],
            '6 omlaag' => [6, 5], '7 omlaag' => [7, 5], '8 omhoog' => [8, 10], '9 omhoog' => [9, 10],
            '12,47' => [1247, 1245], '12,48' => [1248, 1250], '12,52' => [1252, 1250], '-12,48' => [-1248, -1250],
        ];
    }

    #[DataProvider('cashCases')]
    public function testCashRoundingToFiveCents(int $in, int $out): void
    {
        self::assertSame($out, TicketMath::roundCash($in));
    }

    public function testDiscountPercentAndAmount(): void
    {
        self::assertSame(250, TicketMath::discountOn(2500, ['type' => 'percent', 'value' => 10]));
        self::assertSame(33, TicketMath::discountOn(333, ['type' => 'percent', 'value' => 10]), '33,3 → 33');
        self::assertSame(17, TicketMath::discountOn(335, ['type' => 'percent', 'value' => 5]), '16,75 → 17 (half naar boven)');
        self::assertSame(500, TicketMath::discountOn(2500, ['type' => 'amount', 'value' => 500]));
        self::assertSame(2500, TicketMath::discountOn(2500, ['type' => 'amount', 'value' => 9999]), 'Nooit meer dan het bedrag');
        self::assertSame(2500, TicketMath::discountOn(2500, ['type' => 'percent', 'value' => 100]));
        self::assertSame(0, TicketMath::discountOn(2500, null));
    }

    public function testDistributeSumsExactlyAndFollowsWeights(): void
    {
        self::assertSame([34, 33, 33], TicketMath::distribute(100, [1, 1, 1]));
        self::assertSame([50, 0, 50], TicketMath::distribute(100, [5, 0, 5]));
        self::assertSame([0, 0], TicketMath::distribute(0, [3, 4]));
        // Willekeurige gevallen: som klopt altijd en geen deel groter dan zijn gewicht.
        mt_srand(42);
        for ($run = 0; $run < 500; $run++) {
            $weights = [];
            for ($i = 0, $n = mt_rand(1, 8); $i < $n; $i++) {
                $weights[] = mt_rand(0, 5000);
            }
            $amount = mt_rand(0, array_sum($weights));
            $parts = TicketMath::distribute($amount, $weights);
            self::assertSame(array_sum($weights) > 0 ? $amount : 0, array_sum($parts));
            foreach ($parts as $i => $p) {
                self::assertLessThanOrEqual($weights[$i], $p);
                self::assertGreaterThanOrEqual(0, $p);
            }
        }
    }

    public function testProportionalRoundsHalfUp(): void
    {
        self::assertSame(333, TicketMath::proportional(1000, 1, 3));
        self::assertSame(667, TicketMath::proportional(1000, 2, 3));
        self::assertSame(1000, TicketMath::proportional(1000, 3, 3));
    }

    public function testVatBreakdownPerLabelAtTicketLevel(): void
    {
        $vat = TicketMath::vatBreakdown([
            ['tax_label' => 'A', 'tax_rate_basis_points' => 2100, 'total_cents' => 350],
            ['tax_label' => 'A', 'tax_rate_basis_points' => 2100, 'total_cents' => 350],
            ['tax_label' => 'B', 'tax_rate_basis_points' => 1200, 'total_cents' => 2400],
            ['tax_label' => 'D', 'tax_rate_basis_points' => 0, 'total_cents' => 500],
        ]);
        self::assertSame([
            ['tax_label' => 'A', 'tax_rate_basis_points' => 2100, 'total_cents' => 700, 'net_cents' => 579, 'vat_cents' => 121],
            ['tax_label' => 'B', 'tax_rate_basis_points' => 1200, 'total_cents' => 2400, 'net_cents' => 2143, 'vat_cents' => 257],
            ['tax_label' => 'D', 'tax_rate_basis_points' => 0, 'total_cents' => 500, 'net_cents' => 500, 'vat_cents' => 0],
        ], $vat, 'Per label op het totaal: 2× 3,50 aan 21 % = 1,21 btw (per regel zou 2× 0,61 = 1,22 zijn)');
    }

    public function testJournalHashAndCanonicalJson(): void
    {
        self::assertSame(FiscalJournal::canonical(['b' => 1, 'a' => ['y' => 2, 'x' => 'é/€']]), FiscalJournal::canonical(['a' => ['x' => 'é/€', 'y' => 2], 'b' => 1]));
        self::assertSame('{"a":{"x":"é/€","y":2},"b":1}', FiscalJournal::canonical(['b' => 1, 'a' => ['y' => 2, 'x' => 'é/€']]));
        self::assertSame([3, 1, 2], json_decode(FiscalJournal::canonical(['l' => [3, 1, 2]]), true)['l'], 'Lijsten behouden hun volgorde');
        $h1 = FiscalJournal::hash(FiscalJournal::GENESIS, 1, 1, 'ticket.sale', '{"a":1}');
        self::assertSame(hash('sha256', FiscalJournal::GENESIS . '|1|1|ticket.sale|{"a":1}'), $h1);
        self::assertNotSame($h1, FiscalJournal::hash(FiscalJournal::GENESIS, 1, 1, 'ticket.sale', '{"a":2}'));
        self::assertNotSame($h1, FiscalJournal::hash(FiscalJournal::GENESIS, 2, 1, 'ticket.sale', '{"a":1}'), 'Vestiging zit in de hash');
    }
}
