<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Core\Config;
use App\Core\Http\ValidationException;
use RuntimeException;

/**
 * PIN-hashing met pepper.
 *
 * Een PIN van 4-6 cijfers is met elke hash in seconden te kraken als de database lekt.
 * Daarom wordt de PIN eerst met HMAC-SHA256 gecombineerd met APP_KEY (alleen in .env,
 * nooit in de database). Een gelekte database alleen is dan niet genoeg.
 */
final class PinHasher
{
    public function __construct(
        private PasswordHasher $hasher,
        private Config $config,
    ) {
    }

    public function hash(string $pin): string
    {
        return $this->hasher->hash($this->pepper($pin));
    }

    public function verify(string $pin, string $hash): bool
    {
        return $this->hasher->verify($this->pepper($pin), $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return $this->hasher->needsRehash($hash);
    }

    public function verifyDummy(string $pin): void
    {
        $this->hasher->verifyDummy($this->pepper($pin));
    }

    /**
     * 4-6 cijfers; geen triviale PIN's (1111, 1234, 4321, ...).
     *
     * @throws ValidationException
     */
    public static function assertAcceptable(string $pin, string $field = 'pin'): void
    {
        if (!preg_match('/^\d{4,6}$/', $pin)) {
            throw ValidationException::field($field, 'De PIN moet uit 4 tot 6 cijfers bestaan.');
        }
        if (count(array_unique(str_split($pin))) === 1
            || str_contains('0123456789', $pin)
            || str_contains('9876543210', $pin)) {
            throw ValidationException::field($field, 'Deze PIN is te eenvoudig.');
        }
    }

    private function pepper(string $pin): string
    {
        return hash_hmac('sha256', $pin, $this->key());
    }

    private function key(): string
    {
        $raw = (string) $this->config->get('app.key', '');
        $key = str_starts_with($raw, 'base64:') ? base64_decode(substr($raw, 7), true) : false;
        if ($key === false || strlen($key) < 32) {
            throw new RuntimeException('APP_KEY ontbreekt of is ongeldig. Genereer er een met scripts/generate-key.php.');
        }

        return $key;
    }
}
