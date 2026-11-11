<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Wachtwoord- en PIN-hashing.
 *
 * Argon2id met OWASP-minimumparameters (19 MiB, t=2, p=1): ~30 ms en 19 MiB per hash.
 * De PHP-standaard (64 MiB, t=4) is te zwaar voor one.com Beginner (4 processen, 128 MB),
 * zeker omdat personeel vaak wisselt. Zie docs/datamodel/sprint-1-voorstel.md § 7.
 * Fallback zonder Argon2: bcrypt cost 11.
 */
class PasswordHasher
{
    private const ARGON_OPTIONS = ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1];
    private const BCRYPT_OPTIONS = ['cost' => 11];

    private ?string $dummyHash = null;

    public function algorithm(): string
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    /** @return array<string, int> */
    public function options(): array
    {
        return $this->algorithm() === PASSWORD_BCRYPT ? self::BCRYPT_OPTIONS : self::ARGON_OPTIONS;
    }

    public function hash(string $plain): string
    {
        return password_hash($plain, $this->algorithm(), $this->options());
    }

    public function verify(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, $this->algorithm(), $this->options());
    }

    /**
     * Voert een verificatie uit tegen een vaste hash, zodat "gebruiker bestaat niet" even lang
     * duurt als "fout wachtwoord" (geen gebruikersopsporing via responstijd).
     */
    public function verifyDummy(string $plain): void
    {
        $this->dummyHash ??= $this->hash('dummy-' . bin2hex(random_bytes(8)));
        password_verify($plain, $this->dummyHash);
    }
}
