<?php

declare(strict_types=1);

namespace App\Services\Security;

/**
 * Centrale plek voor wachtwoord-/PIN-hashing. Gebruikt Argon2id wanneer beschikbaar,
 * anders bcrypt. Bewaar nooit wachtwoorden of PIN-codes in leesbare vorm.
 */
final class PasswordHasher
{
    public function algorithm(): string|int|null
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public function hash(string $plain): string
    {
        return password_hash($plain, $this->algorithm());
    }

    public function verify(string $plain, string $hash): bool
    {
        return password_verify($plain, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, $this->algorithm());
    }
}
