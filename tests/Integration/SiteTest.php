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
        self::assertStringNotContainsString('<script', $html, 'Geen scripts op de startpagina');
        self::assertSame("User-agent: *\nDisallow: /\n", $this->get('/robots.txt'));

        $this->appConfig = ['saas.site_public' => true, 'saas.signup_enabled' => true, 'saas.price_cents' => 2500];
        $html = $this->get('/');
        self::assertStringContainsString('<meta name="robots" content="index, follow">', $html);
        self::assertStringContainsString('href="/aanmelden">Gratis proberen (15 dagen)', $html);
        self::assertStringContainsString('€ 25,00', $html, 'Prijs uit de configuratie');
        self::assertStringContainsString("Disallow: /\n", $this->get('/robots.txt'));
        self::assertStringContainsString('Allow: /help', $this->get('/robots.txt'));
        // Beheer en kassa blijven onvindbaar.
        self::assertStringContainsString('noindex, nofollow', $this->get('/beheer'));
    }

    public function testHelpArticlesSearchAndLinksFromBeheer(): void
    {
        $root = dirname(__DIR__, 2);
        $articles = HelpController::articles($root);
        self::assertCount(11, $articles); // Sprint 14: + QR-bestellen en tafels splitsen
        $html = $this->get('/help');
        self::assertSame(200, $this->status);
        foreach ($articles as $a) {
            self::assertStringContainsString('href="/help/' . $a['slug'] . '"', $html);
        }
        self::assertStringContainsString('data-bind="help-search"', $html);
        $page = $this->get('/help/drankkaart-evenementen-leden');
        self::assertStringContainsString('<h1>Drankkaart, evenementen en ledenprijzen</h1>', $page);
        self::assertStringContainsString('<title>Drankkaart, evenementen en ledenprijzen · HorecaPOS</title>', $page);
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
