<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Env;
use PHPUnit\Framework\TestCase;

final class EnvTest extends TestCase
{
    public function testParsesCommonFormats(): void
    {
        $parsed = Env::parse(<<<'ENV'
            # commentaar
            PLAIN=waarde
            SPACED = met spaties   
            DOUBLE="tekst # geen commentaar"
            SINGLE='letterlijk $HOME'
            INLINE=abc # commentaar
            export EXPORTED=1
            EMPTY=
            ongeldig regel
            1BAD=x
            ENV);

        self::assertSame([
            'PLAIN' => 'waarde',
            'SPACED' => 'met spaties',
            'DOUBLE' => 'tekst # geen commentaar',
            'SINGLE' => 'letterlijk $HOME',
            'INLINE' => 'abc',
            'EXPORTED' => '1',
            'EMPTY' => '',
        ], $parsed);
    }

    public function testRealEnvironmentTakesPrecedenceAndCastsBooleans(): void
    {
        putenv('HORECAPOS_TEST_FLAG=false');
        try {
            self::assertFalse(Env::get('HORECAPOS_TEST_FLAG'));
            self::assertFalse(Env::bool('HORECAPOS_TEST_FLAG', true));
            self::assertSame('fallback', Env::get('HORECAPOS_DOES_NOT_EXIST', 'fallback'));
            self::assertSame(42, Env::int('HORECAPOS_DOES_NOT_EXIST', 42));
        } finally {
            putenv('HORECAPOS_TEST_FLAG');
        }
    }
}
