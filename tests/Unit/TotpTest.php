<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config;
use App\Services\Security\AppKey;
use App\Services\Security\Base32;
use App\Services\Security\SecretBox;
use App\Services\Security\Totp;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TotpTest extends TestCase
{
    public function testRfc6238TestVectors(): void
    {
        $secret = '12345678901234567890'; // RFC 6238, bijlage B (SHA1)
        foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'] as $time => $expected) {
            self::assertSame($expected, Totp::code($secret, Totp::step($time), 8), (string) $time);
        }
    }

    public function testVerifyWindowAndReplayProtection(): void
    {
        $secret = Totp::generateSecret();
        $now = 1_795_000_000;
        $code = Totp::code($secret, Totp::step($now));
        self::assertSame(Totp::step($now), Totp::verify($secret, $code, $now, null));
        self::assertSame(Totp::step($now), Totp::verify($secret, $code, $now + 30, null), '30 s klokafwijking toegestaan');
        self::assertNull(Totp::verify($secret, $code, $now + 90, null), 'Te oud');
        self::assertNull(Totp::verify($secret, $code, $now, Totp::step($now)), 'Al gebruikt: geen replay');
        self::assertNull(Totp::verify($secret, '12345', $now, null));
        self::assertNull(Totp::verify($secret, 'abcdef', $now, null));
    }

    public function testUriAndBase32(): void
    {
        $secret = random_bytes(20);
        self::assertSame($secret, Base32::decode(Base32::encode($secret)));
        self::assertSame($secret, Base32::decode(strtolower(chunk_split(Base32::encode($secret), 4, ' '))), 'Spaties en kleine letters toegestaan');
        self::assertNull(Base32::decode('01!'));
        $uri = Totp::uri($secret, 'zoe@example.test', 'HorecaPOS');
        self::assertStringStartsWith('otpauth://totp/HorecaPOS%3Azoe%40example.test?secret=' . Base32::encode($secret), $uri);
        self::assertStringContainsString('&digits=6&period=30', $uri);
    }

    public function testSecretBoxNeedsTheSameAppKey(): void
    {
        $a = new SecretBox(new AppKey(new Config(['app' => ['key' => 'base64:' . base64_encode(str_repeat('a', 32))]])));
        $b = new SecretBox(new AppKey(new Config(['app' => ['key' => 'base64:' . base64_encode(str_repeat('b', 32))]])));
        $box = $a->encrypt('geheim', 'mfa-secret-v1');
        self::assertStringNotContainsString('geheim', $box);
        self::assertSame('geheim', $a->decrypt($box, 'mfa-secret-v1'));
        $this->expectException(RuntimeException::class);
        $b->decrypt($box, 'mfa-secret-v1');
    }
}
