<?php

declare(strict_types=1);

namespace App\Core\Clock;

use DateTimeImmutable;
use DateTimeZone;

/** Instelbare klok voor tests (time-outs, rate limiting, vervaldata). */
final class FixedClock implements ClockInterface
{
    private DateTimeImmutable $now;

    public function __construct(string $time = '2026-11-11 12:00:00')
    {
        $this->now = new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify(($seconds >= 0 ? '+' : '') . $seconds . ' seconds');
    }
}
