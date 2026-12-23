<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\System\HelpController;

/**
 * Sprint 11: publieke startpagina, hulp, robots.txt en onderhoudsmodus.
 */
final class SiteTest extends ApiTestCase
{
    private function get(string $path): string
    {
        $c = $this->client('198.51.100.60');
        $c->json('GET', $path);
        $this->status = $c->status();
        $this->response = $c->last;

        return $c->last->content();
    }

    private int $status = 0;
    private ?\App\Core\Http\Response $response = null;

    public function testHomePageIsHiddenUntilLaunchAndShowsTrialOnlyWhenSignupIsOpen(): void
    {
        $html = $this->get('/');
        self::assertSame(200, $this->status);
        self::assertStringContainsString('<meta name="robots" content="noindex, nofollow">', $html);
        self::assertStringContainsString('€ 20,00', $html);
        self::assertStringNotContainsString('href="/aanmelden"', $html, 'Zelf aanmelden staat uit');
        self::assertStringContainsString('href="/beheer"', $html);
        self::assertStringContainsString('href="/juridisch/privacy"', $html);
        // Sprint 15: één eigen script (mini-demo) en eigen lettertypes; niets van externe diensten.
        preg_match_all('/<script[^>]*src="([^"]+)"/', $html, $scripts);
        self::assertSame(['site.js'], array_map(static fn (string $s): string => basename((string) parse_url($s, PHP_URL_PATH)), $scripts[1]));
        self::assertDoesNotMatchRegularExpression('#(src|href)="https?://(?!localhost)#', $html, 'Geen externe bronnen (ook geen Google Fonts)');
        self::assertStringContainsString('<html lang="nl-BE">', $html);
        self::assertStringContainsString('data-bind="demo"', $html, 'Mini-demo');
        self::assertStringContainsString('<details class="s-qa">', $html, 'Veelgestelde vragen');
        self::assertStringNotContainsString('s-quote', $html, 'Geen getuigenis zonder echte tekst in .env');
        self::assertSame("User-agent: *\nDisallow: /\n", $this->get('/robots.txt'));

        $this->appConfig = ['saas.site_public' => true, 'saas.signup_enabled' => true, 'saas.price_cents' => 2500];
        $html = $this->get('/');
        self::assertStringContainsString('<meta name="robots" content="index, follow">', $html);
        self::assertStringContainsString('href="/aanmelden">Gratis proberen (15 dagen)', $html);
        self::assertStringContainsString('€ 25,00', $html, 'Prijs uit de configuratie');
        self::assertStringContainsString("Disallow: /\n", $this->get('/robots.txt'));
        self::assertStringContainsString('Allow: /help', $this->get('/robots.txt'));
        self::assertStringContainsString('Allow: /fr$', $this->get('/robots.txt'));

        // Sprint 15: Frans en Engels, met hreflang; getuigenis alleen als ze ingevuld is; seizoen.
        $this->appConfig += ['app.url' => 'https://app.example.test', 'saas.testimonial' => ['quote' => 'Op de fuif ging alles vlot.', 'name' => 'An', 'org' => 'VC Test']];
        $fr = $this->get('/fr');
        self::assertStringContainsString('<html lang="fr-BE">', $fr);
        self::assertStringContainsString('Moins de tracas au bar', $fr);
        self::assertStringContainsString('<link rel="alternate" hreflang="en" href="https://app.example.test/en">', $fr);
        $en = $this->get('/en');
        self::assertStringContainsString('Less hassle behind the bar', $en);
        self::assertStringContainsString('Op de fuif ging alles vlot.', $en);
        self::assertStringContainsString('An, VC Test', $en);
        self::assertStringContainsString('season-zomer', $this->get('/?seizoen=zomer'));
        self::assertStringNotContainsString('season-', $this->get('/?seizoen=geen'));
        self::assertStringNotContainsString('season-', $this->get('/?seizoen=<script>'));
        // Beheer en kassa blijven onvindbaar.
        self::assertStringContainsString('noindex, nofollow', $this->get('/beheer'));
    }

    public function testManualsShowScreenshotsThatExist(): void
    {
        // Sprint 20: de drie handleidingen tonen hun schermafdrukken; elke gebruikte afbeelding bestaat.
        $root = dirname(__DIR__, 2);
        $used = [];
        foreach (glob($root . '/resources/help/*.md') ?: [] as $file) {
            preg_match_all('#^!\[[^\]]*\]\(img/([^)]+)\)$#m', (string) file_get_contents($file), $m);
            foreach ($m[1] as $name) {
                self::assertFileExists($root . '/resources/help/img/' . $name, basename($file) . ' verwijst naar een ontbrekende afbeelding');
                $used[$name] = true;
            }
        }
        self::assertGreaterThan(40, count($used));
        foreach (['handleiding-bediening' => 'gsm-pin.jpg', 'handleiding-kassa' => 'kassa-cash.jpg', 'handleiding-beheer' => 'beheer-catalogus.jpg'] as $slug => $img) {
            $page = $this->get('/help/' . $slug);
            self::assertSame(200, $this->status);
            self::assertStringContainsString('<figure class="help-shot', $page);
            self::assertStringContainsString('src="/assets/help/' . $img . '"', $page);
            self::assertStringNotContainsString('![', $page, 'Geen ruwe afbeeldingscode zichtbaar');
        }
        self::assertStringContainsString('★', $this->get('/help/handleiding-bediening'), 'UTF-8 blijft heel (geen \\R-splitsing op byte 0x85)');
    }

    public function testHelpArticlesSearchAndLinksFromBeheer(): void
    {
        $root = dirname(__DIR__, 2);
        $articles = HelpController::articles($root);
        self::assertCount(19, $articles); // Sprint 25: kiosk; Sprint 23 + 24: waarborgen, jaaroverzicht; Sprint 14: + QR-bestellen en tafels splitsen; Sprint 16: + hardware; Sprint 17: + vestigingen; Sprint 20: 3 handleidingen
        $html = $this->get('/help');
        self::assertSame(200, $this->status);
        foreach ($articles as $a) {
            self::assertStringContainsString('href="/help/' . $a['slug'] . '"', $html);
        }
        self::assertStringContainsString('data-bind="help-search"', $html);
        $page = $this->get('/help/drankkaart-evenementen-leden');
        self::assertStringContainsString('<h1>Drankkaart, evenementen en ledenprijzen</h1>', $page);
        self::assertStringContainsString('<title>Drankkaart, evenementen en ledenprijzen · HorecaPOS</title>', $page);
        // *cursief* wordt <em>, zonder zichtbare sterretjes.
        $page = $this->get('/help/eerste-stappen');
        self::assertStringContainsString('<em>Kassagegevens wissen</em>', $page);
        self::assertStringNotContainsString('*Kassagegevens wissen*', $page);
        self::assertStringContainsString('deel <em>Internet of wifi weg</em>', $this->get('/help/handleiding-kassa'));
        $this->get('/help/bestaat-niet');
        self::assertSame(404, $this->status);
        $this->get('/help/..%2F..%2Fetc');
        self::assertSame(404, $this->status);

        // Elk artikel waar "? Hulp" in Beheer naar verwijst, bestaat.
        preg_match('/var HELP = \{(.+?)\};/s', (string) file_get_contents($root . '/resources/js/beheer.js'), $m);
        preg_match_all("/'([a-z0-9-]+)'/", $m[1], $slugs);
        self::assertNotEmpty($slugs[1]);
        foreach (array_unique($slugs[1]) as $slug) {
            self::assertContains($slug, array_column($articles, 'slug'), $slug);
        }
    }

    public function testMaintenanceModeBlocksEverythingButHealth(): void
    {
        $this->appConfig = ['app.maintenance' => true];
        $c = $this->client('198.51.100.61');
        $body = $c->json('GET', '/api/v1/auth/me');
        self::assertSame([503, 'maintenance'], [$c->status(), $body['error']['code']]);
        self::assertSame('300', $c->last->header('retry-after'));
        $c->json('POST', '/api/v1/auth/login', ['email' => 'x@example.test', 'password' => 'x'], false);
        self::assertSame(503, $c->status());
        $this->get('/beheer');
        self::assertSame(503, $this->status);
        self::assertSame('nosniff', $this->response?->header('x-content-type-options'), 'Veiligheidsheaders blijven');
        $this->get('/api/health');
        self::assertSame(200, $this->status);
    }
}
