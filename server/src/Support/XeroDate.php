<?php

namespace Fleetbase\Xero\Support;

use Carbon\CarbonImmutable;

/**
 * Xero's date formats.
 *
 * Its JSON carries times in the old Microsoft .NET form, `/Date(1439434356790+0000)/`: a Unix
 * timestamp in milliseconds, sometimes followed by an offset. Some fields also come as plain
 * ISO strings (`UpdatedDateUTCString`), and requests take `YYYY-MM-DD`.
 */
final class XeroDate
{
    /**
     * Read a time from a Xero response. Returns null for anything that is not a time.
     */
    public static function parse(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        // The offset after the milliseconds is ignored on purpose: the number is already UTC.
        if (preg_match('#/Date\((-?\d+)(?:[+-]\d{4})?\)/#', $value, $matches) === 1) {
            return CarbonImmutable::createFromTimestampMs((int) $matches[1], 'UTC');
        }

        try {
            // Xero's ISO strings are UTC whether or not they end in Z.
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A date for a request body: `2026-12-11`.
     */
    public static function date(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        // Xero's own dates (an organisation's lock dates) come in either of its formats.
        return self::parse($value)?->format('Y-m-d');
    }

    /**
     * The value of the `If-Modified-Since` header: a UTC time as `2026-12-11T09:30:00`.
     */
    public static function modifiedSince(\DateTimeInterface $since): string
    {
        return CarbonImmutable::instance($since)->utc()->format('Y-m-d\TH:i:s');
    }
}
