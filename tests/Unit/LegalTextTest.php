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

    public function testItalicWithoutBreakingBoldListsOrLiteralAsterisks(): void
    {
        self::assertSame('<p>Kies <em>Kassagegevens wissen</em>, na een export.</p>', LegalText::toHtml('Kies *Kassagegevens wissen*, na een export.'));
        self::assertSame('<p><strong>Vet</strong> en <em>schuin</em> en <strong>weer vet</strong></p>', LegalText::toHtml('**Vet** en *schuin* en **weer vet**'));
        self::assertSame('<p><em>x</em></p>', LegalText::toHtml('*x*'));
        // Cursief over een regeleinde binnen één alinea.
        self::assertSame('<p>als <em>betaald maar nog niet afgerekend</em>.</p>', LegalText::toHtml("als *betaald maar\nnog niet afgerekend*."));
        // Lijst met "* " als opsommingsteken, met cursief in het item.
        self::assertSame('<ul><li>een <em>a</em></li><li><strong>twee</strong></li></ul>', LegalText::toHtml("* een *a*\n* **twee**"));
        // Sterretjes in woorden, met spaties eromheen, alleen of in `code`: gewoon tekst.
        foreach (['a*b*c', '2 * 3 * 4', 'tel*', 'een * ster', '* ', 'Code `*niet*` hier', 'leeg ** hier'] as $md) {
            self::assertStringNotContainsString('<em>', LegalText::toHtml($md), $md);
        }
        self::assertSame('<p>Code `*niet*` en <em>wel</em></p>', LegalText::toHtml('Code `*niet*` en *wel*'));
        // Geen ruwe HTML via cursief.
        self::assertSame('<p><em>&lt;b onclick=&quot;x&quot;&gt;</em></p>', LegalText::toHtml('*<b onclick="x">*'));
    }

    public function testImagesOnlyForHelpAndOnlyFromOwnFolder(): void
    {
        $md = "![Het menu](img/kassa-menu.jpg)\n\n![Gsm](img/gsm-pin.jpg)";
        self::assertSame('<p>![Het menu](img/kassa-menu.jpg)</p>' . "\n" . '<p>![Gsm](img/gsm-pin.jpg)</p>', LegalText::toHtml($md), 'Zonder imageBase: gewoon tekst');
        $html = LegalText::toHtml($md, '/assets/help/');
        self::assertSame('<figure class="help-shot"><img src="/assets/help/kassa-menu.jpg" alt="Het menu" loading="lazy" decoding="async"><figcaption>Het menu</figcaption></figure>' . "\n"
            . '<figure class="help-shot help-shot-phone"><img src="/assets/help/gsm-pin.jpg" alt="Gsm" loading="lazy" decoding="async"><figcaption>Gsm</figcaption></figure>', $html);
        foreach (['![x](img/../../.env)', '![x](https://evil.example/a.jpg)', '![x](img/a.svg)', '![x](img/A.JPG)', '![x](/img/a.jpg)', '![x" onerror="y](img/a.jpg) z', '![x](img/a.jpg"onerror=x)'] as $bad) {
            $out = LegalText::toHtml($bad, '/assets/help/');
            self::assertStringNotContainsString('<img', $out, $bad);
        }
        self::assertStringContainsString('alt="a &quot;b&quot; &lt;c&gt;"', LegalText::toHtml('![a "b" <c>](img/a.jpg)', '/x/'));
    }

    public function testMultibyteCharactersSurviveLineSplitting(): void
    {
        // Regressie: \R zonder u-vlag splitste op byte 0x85 (o.a. in ★ en Å).
        self::assertSame('<p>Met ★ Vaak en Å</p>', LegalText::toHtml("Met ★ Vaak en Å"));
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
