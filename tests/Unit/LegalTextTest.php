<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\System\LegalText;
use PHPUnit\Framework\TestCase;

final class LegalTextTest extends TestCase
{
    public function testRendersSafeSubsetAndEscapesEverything(): void
    {
        $html = LegalText::toHtml("# Titel\n\nTekst **vet** <script>x</script>\nnog\n\n- een\n- twee\n\n1. eerste\n\n| A | B |\n|---|---|\n| 1 | <b>2</b> |");
        self::assertSame('<h1>Titel</h1>' . "\n" . '<p>Tekst <strong>vet</strong> &lt;script&gt;x&lt;/script&gt; nog</p>' . "\n" . '<ul><li>een</li><li>twee</li></ul>' . "\n"
            . '<ol><li>eerste</li></ol>' . "\n" . '<div class="table-wrap"><table class="table"><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>1</td><td>&lt;b&gt;2&lt;/b&gt;</td></tr></tbody></table></div>', $html);
    }

    public function testOnlyKnownDocuments(): void
    {
        self::assertNull(LegalText::file('/x', '../../etc/passwd'));
        self::assertNull(LegalText::file('/x', 'onbekend'));
        foreach (LegalText::DOCUMENTS as $doc) {
            $file = LegalText::file(dirname(__DIR__, 2), $doc);
            self::assertFileExists((string) $file);
            self::assertStringContainsString('CONCEPT', (string) file_get_contents((string) $file), 'Concept tot de jurist het nakeek');
        }
    }
}
