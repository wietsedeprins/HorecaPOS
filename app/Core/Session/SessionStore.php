<?php

declare(strict_types=1);

namespace App\Core\Session;

use App\Core\Http\Request;

/**
 * Opslag van sessiegegevens. Productie: PHP-bestandssessies (NativeSessionStore).
 * Tests: ArraySessionStore.
 */
interface SessionStore
{
    /** Laadt de sessie. Bij $writable = false wordt ze meteen weer gesloten (geen lock). */
    public function start(Request $request, bool $writable): void;

    /** Heropent een read-only geladen sessie om te schrijven. */
    public function reopenWritable(): void;

    /** @return array<string, mixed> */
    public function all(): array;

    public function set(string $key, mixed $value): void;

    public function remove(string $key): void;

    public function clear(): void;

    /** Nieuwe sessie-ID; oude sessie vervalt (na login of rolwissel). */
    public function regenerateId(): void;

    /** Schrijft weg en geeft de lock vrij. */
    public function close(): void;
}
