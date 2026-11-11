<?php

declare(strict_types=1);

namespace App\Core\Clock;

use DateTimeImmutable;

interface ClockInterface
{
    /** Huidige tijd in UTC. */
    public function now(): DateTimeImmutable;
}
