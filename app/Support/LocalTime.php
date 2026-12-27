<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Dates are stored in UTC: shows them in the local time of the users.
 */
class LocalTime
{
    public static function format(DateTimeInterface $date, string $format = 'd.m.Y H:i'): string
    {
        return Carbon::instance($date)->setTimezone(config('app.local_timezone'))->format($format);
    }
}
