<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Http\Request;
use PHPUnit\Framework\TestCase;

/** Docker-installatie: doorgestuurde headers enkel aanvaarden van de eigen reverse proxy. */
final class TrustedProxiesTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([]);
    }

    private function req(string $remote, string $xff = '', string $proto = ''): Request
    {
        $headers = [];
        if ($xff !== '') {
            $headers['X-Forwarded-For'] = $xff;
        }
        if ($proto !== '') {
            $headers['X-Forwarded-Proto'] = $proto;
        }

        return new Request('GET', '/', [], [], $headers, [], ['REMOTE_ADDR' => $remote]);
    }

    public function testEmptyListKeepsOldBehaviour(): void
    {
        $r = $this->req('10.0.0.5', '203.0.113.7, 10.0.0.5', 'https');
        self::assertSame('203.0.113.7', $r->ip(true));
        self::assertTrue($r->isSecure(true));
        self::assertSame('10.0.0.5', $r->ip(false));
        self::assertFalse($r->isSecure(false));
    }

    public function testHeadersFromUnlistedAddressAreIgnored(): void
    {
        Request::setTrustedProxies(['172.18.0.0/16']);
        $r = $this->req('198.51.100.9', '1.2.3.4', 'https');
        self::assertSame('198.51.100.9', $r->ip(true));
        self::assertFalse($r->isSecure(true));
    }

    public function testRightmostUntrustedHopIsTheClient(): void
    {
        Request::setTrustedProxies(['172.18.0.0/16', '::1']);
        // De client zette zelf "6.6.6.6" vooraan; de proxy voegde het echte adres toe.
        $r = $this->req('172.18.0.3', '6.6.6.6, 203.0.113.7', 'https');
        self::assertSame('203.0.113.7', $r->ip(true));
        self::assertTrue($r->isSecure(true));

        // Twee eigen proxy's achter elkaar.
        $r = $this->req('172.18.0.3', '203.0.113.7, 172.18.0.9');
        self::assertSame('203.0.113.7', $r->ip(true));

        // Alleen proxy-adressen: val terug op REMOTE_ADDR.
        $r = $this->req('172.18.0.3', '172.18.0.9');
        self::assertSame('172.18.0.3', $r->ip(true));

        // Rommel in de keten: niet verder naar links kijken.
        $r = $this->req('172.18.0.3', '6.6.6.6, rommel');
        self::assertSame('172.18.0.3', $r->ip(true));
    }

    public function testSingleAddressesAndIpv6(): void
    {
        Request::setTrustedProxies(['192.168.1.10', '2001:db8::/32']);
        self::assertSame('203.0.113.7', $this->req('192.168.1.10', '203.0.113.7')->ip(true));
        self::assertSame('192.168.1.11', $this->req('192.168.1.11', '203.0.113.7')->ip(true));
        self::assertSame('2001:db9::1', $this->req('2001:db8::5', '2001:db9::1, 2001:db8::7')->ip(true));
        self::assertSame('192.168.1.10', $this->req('192.168.1.10', '2001:db8::7')->ip(true));
        // Ongeldige ingangen vertrouwen niets.
        Request::setTrustedProxies(['172.18.0.0/99', 'geen-ip']);
        self::assertSame('172.18.0.3', $this->req('172.18.0.3', '203.0.113.7')->ip(true));
    }
}
