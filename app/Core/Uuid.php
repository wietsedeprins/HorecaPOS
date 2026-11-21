<?php

declare(strict_types=1);

namespace App\Core;

/**
 * UUID-hulpfuncties. Versie 7 (tijdgeordend) houdt indexen compact; toestellen mogen ook v4 sturen.
 * Opslag als BINARY(16).
 */
final class Uuid
{
    public static function v7(?int $unixMs = null): string
    {
        $ms = $unixMs ?? (int) floor(microtime(true) * 1000);
        $bytes = substr(pack('J', $ms), 2, 6) . random_bytes(10);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70); // versie 7
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80); // variant RFC 4122

        return self::toString($bytes);
    }

    public static function isValid(string $uuid): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $uuid);
    }

    public static function toBinary(string $uuid): string
    {
        if (!self::isValid($uuid)) {
            throw new \InvalidArgumentException('Ongeldige UUID.');
        }

        return (string) hex2bin(str_replace('-', '', strtolower($uuid)));
    }

    public static function toString(string $binary): string
    {
        $hex = bin2hex($binary);

        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4) . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20);
    }
}
