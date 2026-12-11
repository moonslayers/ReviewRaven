<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

final class DateParser
{
    /**
     * Normalize a date value into a Carbon instance.
     *
     * Accepts DateTimeInterface instances and any string Carbon can parse.
     * Returns null for null or blank values.
     */
    public static function parse(mixed $value): ?Carbon
    {
        return match (true) {
            $value instanceof DateTimeInterface => Carbon::instance($value),
            filled($value) => Carbon::parse($value),
            default => null,
        };
    }
}
