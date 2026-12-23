<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Sprint 26: de print-bridge leest de papiersensor (ESC/POS DLE EOT 4). Het script zelf start
 * meteen (CLI), dus deze test haalt alleen de pure functie paperStatus() eruit.
 */
final class PrintBridgePaperTest extends TestCase
{
    private static ?object $bridge = null;

    private static function paper(?string $byte): ?string
    {
        if (self::$bridge === null) {
            $src = (string) file_get_contents(__DIR__ . '/../../scripts/print-bridge.php');
            self::assertSame(1, preg_match('/public static function paperStatus\(\?string \$byte\): \?string\s*\{.*?\n    \}\n/s', $src, $m));
            self::$bridge = eval('return new class { ' . $m[0] . ' };');
        }

        return self::$bridge::paperStatus($byte);
    }

    public function testPaperStatusBits(): void
    {
        self::assertSame('ok', self::paper("\x12"), 'Papier in orde');
        self::assertSame('Papier bijna op', self::paper("\x1E"), 'Sensor bijna op (bits 2-3)');
        self::assertSame('Papier op', self::paper("\x72"), 'Papier op (bits 5-6)');
        self::assertSame('Papier op', self::paper("\x7E"));
        self::assertNull(self::paper(null), 'Geen antwoord: niets zeggen over papier');
        self::assertNull(self::paper("\xFF"), 'Geen geldige statusbyte');
        self::assertNull(self::paper('ab'));
    }
}
