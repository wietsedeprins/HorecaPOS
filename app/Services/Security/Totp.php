<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Time-based One-Time Password (RFC 6238, HMAC-SHA1, 30 s, 6 cijfers) — compatibel met
 * Google/Microsoft Authenticator, 1Password en de wachtwoordapp van iOS/macOS.
 */
final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;

    /** Nieuw geheim van 160 bit (aanbevolen lengte voor HMAC-SHA1). */
    public static function generateSecret(): string
    {
        return random_bytes(20);
    }

    public static function step(int $unixTime): int
    {
        return intdiv($unixTime, self::PERIOD);
    }

    public static function code(string $secret, int $step, int $digits = self::DIGITS): string
    {
        $counter = pack('N*', 0, $step); // 64-bit big-endian (hoge 32 bits = 0 tot het jaar 6000+)
        $hash = hash_hmac('sha1', $counter, $secret, true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Controleert een code met ±$window tijdstappen speling en weigert hergebruik.
     *
     * @return int|null de gebruikte tijdstap, of null bij een ongeldige/hergebruikte code
     */
    public static function verify(string $secret, string $code, int $unixTime, ?int $lastUsedStep, int $window = 1): ?int
    {
        $code = preg_replace('/\s/', '', $code) ?? '';
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return null;
        }
        $current = self::step($unixTime);
        for ($offset = -$window; $offset <= $window; $offset++) {
            $step = $current + $offset;
            if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                continue; // al gebruikt (of ouder): geen replay
            }
            if (hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
            . '?secret=' . Base32::encode($secret)
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }
}
