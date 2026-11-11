<?php

declare(strict_types=1);

namespace App\Core\Session;

use App\Core\Http\Request;

/**
 * Sessie in het geheugen, voor tests. Eén instantie = één client (browser/toestel).
 */
final class ArraySessionStore implements SessionStore
{
    /** @var array<string, mixed> */
    private array $data = [];

    private int $generation = 1;

    public function start(Request $request, bool $writable): void
    {
    }

    public function reopenWritable(): void
    {
    }

    public function all(): array
    {
        return $this->data;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    public function clear(): void
    {
        $this->data = [];
    }

    public function regenerateId(): void
    {
        $this->generation++;
    }

    public function close(): void
    {
    }

    /** Aantal keer dat de sessie-ID vernieuwd werd (voor tests). */
    public function generation(): int
    {
        return $this->generation;
    }
}
