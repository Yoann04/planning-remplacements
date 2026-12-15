<?php

namespace App\Service;

use Psr\Clock\ClockInterface;

/** Heure actuelle en UTC : toutes les heures enregistrées en base le sont en UTC (voir Kernel::boot). */
final class Utc
{
    public static function now(ClockInterface $clock): \DateTimeImmutable
    {
        return $clock->now()->setTimezone(new \DateTimeZone('UTC'));
    }
}
