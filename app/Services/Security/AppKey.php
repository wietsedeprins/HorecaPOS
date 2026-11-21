<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Core\Config;
use RuntimeException;

/**
 * Toegang tot APP_KEY en daarvan afgeleide sleutels (HKDF), zodat elk doel een eigen sleutel heeft.
 */
final class AppKey
{
    public function __construct(private Config $config)
    {
    }

    public function raw(): string
    {
        $value = (string) $this->config->get('app.key', '');
        $key = str_starts_with($value, 'base64:') ? base64_decode(substr($value, 7), true) : false;
        if ($key === false || strlen($key) < 32) {
            throw new RuntimeException('APP_KEY ontbreekt of is ongeldig. Genereer er een met scripts/generate-key.php.');
        }

        return $key;
    }

    /** Afgeleide sleutel van 32 bytes voor een specifiek doel (bv. "mfa-secret-v1"). */
    public function derive(string $purpose): string
    {
        return hash_hkdf('sha256', $this->raw(), 32, 'horecapos:' . $purpose);
    }
}
