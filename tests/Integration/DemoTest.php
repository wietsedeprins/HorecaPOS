<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Security\PasswordHasher;
use App\Modules\Qr\DemoService;
use App\Services\Security\Base32;
use App\Services\Security\Totp;
use App\Services\Tasks\TaskRunner;

/**
 * Sprint 15 (idee 2, "Scan mij"): demovereniging voor de startpagina.
 */
final class DemoTest extends ApiTestCase
{
    public function testPlatformCreatesDemoAndGuestOrdersAreSimulated(): void
    {
        $this->appConfig = ['app.url' => 'https://app.example.test'];
        $real = $this->bootstrapOrganization('Café Echt');
        $before = $this->client();
        $before->json('GET', '/', [], false);
        self::assertStringNotContainsString('data-bind="demo-qr"', (string) $before->last->content(), 'Zonder demo geen "Scan mij"');

        // Platformbeheer maakt de demo aan (twee keer = één demo).
        $this->db->query('INSERT INTO POS_platform_users (email, display_name, password_hash) VALUES (?, ?, ?)', ['wiet@example.test', 'Wiet', (new PasswordHasher())->hash('Platform-Wachtwoord-123')]);
        $p = $this->client('198.51.100.90');
        $p->json('POST', '/api/v1/platform/login', ['email' => 'wiet@example.test', 'password' => 'Platform-Wachtwoord-123']);
        $secret = Base32::decode(str_replace(' ', '', $p->json('POST', '/api/v1/platform/mfa/enroll')['data']['secret']));
        $p->json('POST', '/api/v1/platform/mfa/verify', ['code' => Totp::code((string) $secret, Totp::step($this->clock->now()->getTimestamp()))]);
        $d = $p->json('POST', '/api/v1/platform/demo')['data'];
        self::assertSame(200, $p->status(), $p->last->content());
        self::assertTrue($d['created']);
        self::assertFalse($p->json('POST', '/api/v1/platform/demo')['data']['created']);
        $demo = $d['organization_id'];
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM POS_organizations WHERE is_demo = 1')->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_users WHERE organization_id = ?', [$demo])->fetchColumn(), 'Niemand kan op de demo aanmelden');
        self::assertContains(true, array_column($d['organizations'], 'demo'));

        // De startpagina toont "Scan mij" met de link naar de demotafel.
        $link = $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(DemoService::class)->link();
        self::assertStringStartsWith('https://app.example.test/t/T', (string) $link);
        $code = substr((string) $link, strlen('https://app.example.test/t/'));
        $home = $this->client();
        $home->json('GET', '/', [], false);
        self::assertStringContainsString('data-bind="demo-qr"', (string) $home->last->content());

        // Gast: menu zonder open kassa, meteen bevestigd, na 20 seconden klaar; geen echte bestelling.
        $guest = $this->client('203.0.113.80');
        $menu = $guest->json('GET', "/api/v1/guest/$code/menu", [], false)['data'];
        self::assertTrue($menu['available']);
        self::assertCount(7, $menu['products']);
        $variant = (int) $this->db->query("SELECT v.id FROM POS_product_variants v JOIN POS_products p ON p.id = v.product_id WHERE p.organization_id = ? AND p.name = 'Pils'", [$demo])->fetchColumn();
        $g = $guest->json('POST', "/api/v1/guest/$code/orders", ['lines' => [['variant_id' => $variant, 'quantity' => 2]]], false)['data'];
        self::assertSame(201, $guest->status(), $guest->last->content());
        self::assertSame(['accepted', true], [$g['status'], $g['demo']]);
        // Een tweede bezoeker kan meteen ook (grens per toestel, niet per tafel).
        $other = $this->client('203.0.113.81');
        $other->json('POST', "/api/v1/guest/$code/orders", ['lines' => [['variant_id' => $variant, 'quantity' => 1]]], false);
        self::assertSame(201, $other->status());
        $this->clock->advance(21);
        self::assertSame('ready', $guest->json('GET', "/api/v1/guest/$code/orders/" . $g['id'], [], false)['data']['status']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders WHERE organization_id = ?', [$demo])->fetchColumn(), 'Geen echte bestelling');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_orders WHERE organization_id = ?', [$real['org']])->fetchColumn());

        // Dagelijkse opruiming: demobestellingen weg, de echte vereniging blijft onaangeroerd.
        $this->app(new \App\Core\Session\ArraySessionStore())->container()->get(TaskRunner::class)->runDue();
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_guest_orders WHERE organization_id = ?', [$demo])->fetchColumn());
        self::assertGreaterThan(0, (int) $this->db->query('SELECT COUNT(*) FROM POS_audit_log WHERE organization_id = ?', [$real['org']])->fetchColumn());
    }
}
