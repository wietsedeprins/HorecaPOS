<?php

declare(strict_types=1);

namespace App\Modules\Printing;

/**
 * Bouwt ESC/POS-bytes (F2: de server maakt de printbytes). Tekst gaat in PC858 (met €).
 * Breedte in tekens: 58 mm = 32, 80 mm = 48 (font A).
 */
final class EscPos
{
    private string $bytes = '';
    private int $scaleX = 1;

    public function __construct(public readonly int $columns = 32)
    {
        $this->bytes = "\x1B@" . "\x1Bt\x13"; // initialiseren + codetabel 19 = PC858
    }

    public static function columnsFor(int $paperWidthMm): int
    {
        return $paperWidthMm >= 80 ? 48 : 32;
    }

    public function align(string $where): self
    {
        $this->bytes .= "\x1Ba" . chr(['left' => 0, 'center' => 1, 'right' => 2][$where] ?? 0);

        return $this;
    }

    public function bold(bool $on = true): self
    {
        $this->bytes .= "\x1BE" . chr($on ? 1 : 0);

        return $this;
    }

    /** Tekengrootte 1–2 in breedte en hoogte (GS !). */
    public function size(int $width = 1, int $height = 1): self
    {
        $width = max(1, min(2, $width));
        $height = max(1, min(2, $height));
        $this->scaleX = $width;
        $this->bytes .= "\x1D!" . chr((($width - 1) << 4) | ($height - 1));

        return $this;
    }

    /** Eén of meer regels tekst, afgebroken op de beschikbare breedte. */
    public function text(string $text): self
    {
        foreach (self::wrap($text, intdiv($this->columns, $this->scaleX)) as $line) {
            $this->bytes .= Cp858::encode($line) . "\n";
        }

        return $this;
    }

    /** Links tekst, rechts een bedrag; lange tekst loopt door op de volgende regel. */
    public function row(string $left, string $right): self
    {
        $width = intdiv($this->columns, $this->scaleX);
        $rightLen = mb_strlen($right);
        $lines = self::wrap($left, max(1, $width - $rightLen - 1));
        $last = array_pop($lines);
        foreach ($lines as $line) {
            $this->bytes .= Cp858::encode($line) . "\n";
        }
        $pad = max(1, $width - mb_strlen((string) $last) - $rightLen);
        $this->bytes .= Cp858::encode($last . str_repeat(' ', $pad) . $right) . "\n";

        return $this;
    }

    public function rule(string $char = '-'): self
    {
        $this->bytes .= str_repeat($char, intdiv($this->columns, $this->scaleX)) . "\n";

        return $this;
    }

    public function feed(int $lines = 1): self
    {
        $this->bytes .= "\x1Bd" . chr(max(0, min(255, $lines)));

        return $this;
    }

    /** Papier doorvoeren en (als er een snijder is) gedeeltelijk afsnijden. */
    public function finish(bool $cutter): self
    {
        $this->bytes .= $cutter ? "\x1DVB\x03" : "\x1Bd\x04";

        return $this;
    }

    /** Puls naar de kassalade (pin 2, 50 ms aan / 500 ms uit). */
    public function drawer(): self
    {
        $this->bytes .= "\x1Bp\x00\x19\xFA";

        return $this;
    }

    public function bytes(): string
    {
        return $this->bytes;
    }

    /** @return list<string> */
    public static function wrap(string $text, int $width): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [''] as $paragraph) {
            // Inspringing (bv. "   + extra") blijft behouden, ook op vervolgregels.
            $indent = str_repeat(' ', min(strlen($paragraph) - strlen(ltrim($paragraph, ' ')), max(0, $width - 8)));
            foreach (self::wrapPlain(trim($paragraph), $width - strlen($indent)) as $line) {
                $out[] = $indent . $line;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function wrapPlain(string $paragraph, int $width): array
    {
        $out = [];
        $line = '';
        foreach (preg_split('/ +/u', $paragraph) ?: [] as $word) {
            while (mb_strlen($word) > $width) { // te lang woord: hard afbreken
                if ($line !== '') {
                    $out[] = $line;
                    $line = '';
                }
                $out[] = mb_substr($word, 0, $width);
                $word = mb_substr($word, $width);
            }
            if ($line === '') {
                $line = $word;
            } elseif (mb_strlen($line) + 1 + mb_strlen($word) <= $width) {
                $line .= ' ' . $word;
            } else {
                $out[] = $line;
                $line = $word;
            }
        }
        $out[] = $line;

        return $out;
    }
}
