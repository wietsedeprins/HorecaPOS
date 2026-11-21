<?php

declare(strict_types=1);

namespace App\Modules\Orders;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Bedrijfsdag: een horecanacht na middernacht hoort bij de vorige dag. De dag wisselt op het
 * ingestelde uur van de vestiging (standaard 05:00, lokale tijd).
 */
final class BusinessDay
{
    public static function for(DateTimeImmutable $now, string $timezone, string $startsAt): string
    {
        $local = $now->setTimezone(new DateTimeZone($timezone));
        if ($local->format('H:i:s') < $startsAt) {
            $local = $local->modify('-1 day');
        }

        return $local->format('Y-m-d');
    }
}
