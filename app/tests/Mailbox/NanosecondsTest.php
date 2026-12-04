<?php

namespace App\Tests\Mailbox;

use App\Mailbox\Nanoseconds;
use PHPUnit\Framework\TestCase;

/** PAR-MAIL-04: the one place that converts the time limits of the probe between seconds and the monotonic clock. */
final class NanosecondsTest extends TestCase
{
    public function testSecondsBecomeWholeNanoseconds(): void
    {
        self::assertSame(1_500_000_000, Nanoseconds::fromSeconds(1.5));
        self::assertSame(30_000_000_000, Nanoseconds::fromSeconds(30.0));
        self::assertSame(1, Nanoseconds::fromSeconds(0.000_000_001));
    }

    public function testNanosecondsBecomeSeconds(): void
    {
        self::assertSame(2.5, Nanoseconds::toSeconds(2_500_000_000));
        self::assertSame(0.0, Nanoseconds::toSeconds(0));
    }

    public function testSelectTimeoutSplitsIntoSecondsAndMicroseconds(): void
    {
        self::assertSame([2, 345_678], Nanoseconds::toSecondsAndMicroseconds(2_345_678_999));
        self::assertSame([0, 0], Nanoseconds::toSecondsAndMicroseconds(999));
    }

    public function testTheClockOnlyMovesForward(): void
    {
        $first = Nanoseconds::now();

        self::assertGreaterThanOrEqual($first, Nanoseconds::now());
    }
}
