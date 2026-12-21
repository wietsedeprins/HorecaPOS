<?php

declare(strict_types=1);

namespace App\Modules\System;

/**
 * Toont de juridische teksten uit resources/legal/*.md (Sprint 10). Een kleine, veilige subset van
 * Markdown: koppen, alinea's, lijsten, tabellen, vet en cursief. Alles wordt eerst ge-escaped; er is geen
 * ruwe HTML en er zijn geen links.
 */
final class LegalText
{
    public const DOCUMENTS = ['voorwaarden', 'privacy', 'verwerkersovereenkomst', 'subverwerkers'];

    public static function file(string $basePath, string $doc): ?string
    {
        return in_array($doc, self::DOCUMENTS, true) ? $basePath . '/resources/legal/' . $doc . '.md' : null;
    }

    /**
     * @param string|null $imageBase Sprint 20 (handleiding): alleen voor helpartikels. Een regel
     *   "![bijschrift](img/naam.jpg)" wordt een afbeelding uit de eigen map (public/assets/help/).
     *   Strikte bestandsnaam: geen paden, geen externe adressen. Zonder $imageBase blijft het tekst.
     */
    public static function toHtml(string $markdown, ?string $imageBase = null): string
    {
        $html = [];
        $para = [];
        $list = null;
        $table = [];
        $flush = static function () use (&$html, &$para, &$list, &$table): void {
            if ($para !== []) {
                // Inline-opmaak pas na het samenvoegen: cursief mag over een regeleinde lopen.
                $html[] = '<p>' . self::inline(implode(' ', $para)) . '</p>';
                $para = [];
            }
            if ($list !== null) {
                $html[] = '<' . $list[0] . '>' . implode('', array_map(static fn (string $i): string => "<li>$i</li>", $list[1])) . '</' . $list[0] . '>';
                $list = null;
            }
            if ($table !== []) {
                $rows = array_values(array_filter($table, static fn (array $r): bool => !preg_match('/^:?-{3,}:?$/', $r[0] ?? '')));
                $out = '<div class="table-wrap"><table class="table"><thead><tr>' . implode('', array_map(static fn (string $c): string => "<th>$c</th>", $rows[0])) . '</tr></thead><tbody>';
                foreach (array_slice($rows, 1) as $r) {
                    $out .= '<tr>' . implode('', array_map(static fn (string $c): string => "<td>$c</td>", $r)) . '</tr>';
                }
                $html[] = $out . '</tbody></table></div>';
                $table = [];
            }
        };
        foreach (preg_split('/\r\n|\r|\n/', $markdown) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '') {
                $flush();
            } elseif ($imageBase !== null && preg_match('#^!\[([^\]]{0,200})\]\(img/([a-z0-9][a-z0-9-]{0,80}\.(?:jpg|png|webp))\)$#', $line, $m) === 1) {
                $flush();
                $alt = htmlspecialchars($m[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $src = htmlspecialchars($imageBase . $m[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $html[] = '<figure class="help-shot' . (str_starts_with($m[2], 'gsm-') ? ' help-shot-phone' : '') . '"><img src="' . $src . '" alt="' . $alt . '" loading="lazy" decoding="async">'
                    . ($alt !== '' ? '<figcaption>' . $alt . '</figcaption>' : '') . '</figure>';
            } elseif (preg_match('/^(#{1,3})\s+(.*)$/', $line, $m) === 1) {
                $flush();
                $level = strlen($m[1]);
                $html[] = "<h$level>" . self::inline($m[2]) . "</h$level>";
            } elseif (str_starts_with($line, '|')) {
                if ($para !== [] || $list !== null) {
                    $flush();
                }
                $table[] = array_map(static fn (string $c): string => self::inline(trim($c)), explode('|', trim($line, '|')));
            } elseif (preg_match('/^(-|\*|\d+\.)\s+(.*)$/', $line, $m) === 1) {
                $type = $m[1] === '-' || $m[1] === '*' ? 'ul' : 'ol';
                if ($list === null || $list[0] !== $type) {
                    $flush();
                    $list = [$type, []];
                }
                $list[1][] = self::inline($m[2]);
            } else {
                if ($list !== null || $table !== []) {
                    $flush();
                }
                $para[] = $line;
            }
        }
        $flush();

        return implode("\n", $html);
    }

    /**
     * Escapen, dan **vet** en *cursief*. Cursief alleen als de sterretjes niet in een woord staan
     * en niet tegen een spatie aan de binnenkant (dus "2 * 3 * 4" en "a*b*c" blijven tekst).
     * Tussen `backticks` verandert niets.
     */
    private static function inline(string $text): string
    {
        $parts = preg_split('/(`[^`]*`)/u', htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $part = (string) preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $part);
                $parts[$i] = (string) preg_replace(self::EMPHASIS, '<em>$1</em>', $part);
            }
        }

        return implode('', $parts);
    }

    /** *cursief*: zie inline(). Ook gebruikt om opmaak uit platte samenvattingen te halen. */
    public const EMPHASIS = '/(?<![\pL\pN*])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![\pL\pN*])/u';
}
