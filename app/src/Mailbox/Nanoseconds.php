<?php

namespace App\Mailbox;

/**
 * The monotonic clock of the probe (`hrtime(true)`, in nanoseconds) and the conversions to and from seconds.
 * All time limits of the probe are in seconds; all deadlines are absolute values on this clock.
 */
final class Nanoseconds
{
    private const PER_SECOND = 1_000_000_000;

    private const PER_MICROSECOND = 1_000;

    /** The current value of the monotonic clock. It never goes back, also when the wall clock is set. */
    public static function now(): int
    {
        return (int) hrtime(true);
    }

    /** Rounds to the nearest nanosecond. */
    public static function fromSeconds(float $seconds): int
    {
        return (int) round($seconds * self::PER_SECOND);
    }

    public static function toSeconds(int $nanoseconds): float
    {
        return $nanoseconds / self::PER_SECOND;
    }

    /**
     * Splits a duration into the two arguments of `stream_select()`. Rounds down to whole microseconds.
     *
     * @return array{int, int} seconds and microseconds
     */
    public static function toSecondsAndMicroseconds(int $nanoseconds): array
    {
        return [intdiv($nanoseconds, self::PER_SECOND), intdiv($nanoseconds % self::PER_SECOND, self::PER_MICROSECOND)];
    }
}
