<?php

declare(strict_types=1);

namespace Tests\Integration;

/**
 * Sprint 19 (A): Beheer v2 met zijbalk. De haakjes voor beheer.js (data-main, data-group,
 * data-tab, data-panel) blijven bestaan, elk onderdeel heeft precies één knop, en de pagina's
 * blijven CSP-veilig (geen inline script of stijl).
 */
final class Sprint19Test extends ApiTestCase
{
    private const TABS = ['start', 'catalog', 'floor', 'stock', 'qr', 'reports', 'analytics', 'activity', 'club', 'users', 'roles',
        'devices', 'printers', 'terminals', 'hardware', 'settings', 'locations', 'billing', 'audit', 'account'];

    private function page(string $path): string
    {
        $c = $this->client('198.51.100.61');
        $c->json('GET', $path);
        self::assertSame(200, $c->status(), $path);

        return $c->last->content();
    }

    public function testBeheerHasSidebarWithOneButtonPerPanel(): void
    {
        $html = $this->page('/beheer');
        self::assertStringContainsString('class="sidebar"', $html);
        self::assertMatchesRegularExpression('#/assets/css/admin\.css\?v=#', $html);
        self::assertStringContainsString('class="admin-app"', $html);
        foreach (self::TABS as $tab) {
            self::assertSame(1, substr_count($html, 'data-tab="' . $tab . '"'), "één knop voor $tab");
            self::assertSame(1, substr_count($html, 'data-panel="' . $tab . '"'), "één paneel voor $tab");
        }
        foreach (['start', 'verkoop', 'cijfers', 'vereniging', 'team', 'toestellen', 'instellingen'] as $group) {
            self::assertSame(1, substr_count($html, 'data-main="' . $group . '"'), "groep $group");
            self::assertSame(1, substr_count($html, 'data-group="' . $group . '"'), "groep $group");
        }
        foreach (['user-name', 'user-sub', 'user-initials', 'help-link', 'page-title', 'page-crumb', 'dash', 'dash-bars', 'sc-items'] as $bind) {
            self::assertStringContainsString('data-bind="' . $bind . '"', $html);
        }
        foreach (['nav-toggle', 'nav-close', 'my-account', 'logout'] as $action) {
            self::assertStringContainsString('data-action="' . $action . '"', $html);
        }
        self::assertCsp($html);
    }

    public function testPlatformAndSignupUseTheSameStyle(): void
    {
        $platform = $this->page('/platform');
        self::assertStringContainsString('class="sidebar"', $platform);
        foreach (['verenigingen', 'demo', 'facturen', 'hardware', 'lancering', 'audit'] as $id) {
            self::assertStringContainsString('href="#' . $id . '"', $platform);
            self::assertStringContainsString('id="' . $id . '"', $platform);
        }
        foreach (['orgs', 'support', 'invoices', 'hardware', 'launch', 'audit', 'user-name'] as $bind) {
            self::assertSame(1, substr_count($platform, 'data-bind="' . $bind . '"'), $bind);
        }
        self::assertCsp($platform);
        $signup = $this->page('/aanmelden');
        self::assertStringContainsString('admin.css', $signup);
        self::assertCsp($signup);
    }

    public function testKassaKeepsItsOwnStyle(): void
    {
        self::assertStringNotContainsString('admin.css', $this->page('/kassa'));
    }

    private static function assertCsp(string $html): void
    {
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html, 'geen inline stijl (CSP)');
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, 'geen inline script (CSP)');
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html, 'geen inline event handlers');
    }
}
