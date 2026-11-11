<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Willekeurige tokens en koppelcodes. In de database komen alleen SHA-256-hashes.
 */
final class TokenGenerator
{
    /** Zonder verwarrende tekens (0/O, 1/I/L). 32 tekens = 5 bit per teken. */
    private const PAIRING_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** 256-bit token, base64url (43 tekens). */
    public function token(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /** Koppelcode van 8 tekens, weergegeven als XXXX-XXXX. */
    public function pairingCode(): string
    {
        $alphabet = self::PAIRING_ALPHABET;
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    public static function normalizePairingCode(string $code): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
    }

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }
}
