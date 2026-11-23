<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Analytics\Csv;
use PHPUnit\Framework\TestCase;

final class CsvTest extends TestCase
{
    public function testExcelFormatWithBomSemicolonAndDecimalComma(): void
    {
        self::assertSame("\xEF\xBB\xBFa;12,50;-3,05\r\n", Csv::build([['a', Csv::eur(1250), Csv::eur(-305)]]));
        self::assertSame(['1,5', '0', '-0,2', '24'], [Csv::qty(1500), Csv::qty(0), Csv::qty(-200), Csv::qty(24000)]);
    }

    public function testFormulasAreNeutralisedButNegativeNumbersStay(): void
    {
        $csv = Csv::build([['=HYPERLINK("x")', '+1+1', '-1+cmd', '@SUM(A1)', "\tx", '-12,50', '-3']]);
        self::assertSame("\xEF\xBB\xBF\"'=HYPERLINK(\"\"x\"\")\";'+1+1;'-1+cmd;'@SUM(A1);'\tx;-12,50;-3\r\n", $csv);
    }

    public function testSeparatorsAndNewlinesAreQuoted(): void
    {
        self::assertSame("\xEF\xBB\xBF\"Croque; extra kaas\";\"regel 1\nregel 2\"\r\n", Csv::build([['Croque; extra kaas', "regel 1\nregel 2"]]));
    }
}
