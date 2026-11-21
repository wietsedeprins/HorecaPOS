<?php

declare(strict_types=1);

namespace App\Services\Security;

use RuntimeException;

/**
 * Symmetrische versleuteling met libsodium (XSalsa20-Poly1305). Sleutel afgeleid van APP_KEY.
 */
final class SecretBox
{
    public function __construct(private AppKey $appKey)
    {
    }

    public function encrypt(string $plain, string $purpose): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return $nonce . sodium_crypto_secretbox($plain, $nonce, $this->appKey->derive($purpose));
    }

    public function decrypt(string $box, string $purpose): string
    {
        if (strlen($box) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Ongeldige versleutelde waarde.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($box, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($box, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->appKey->derive($purpose),
        );
        if ($plain === false) {
            throw new RuntimeException('Ontsleutelen mislukt (andere APP_KEY?).');
        }

        return $plain;
    }
}
