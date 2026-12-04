<?php

namespace App\Tests\Mailbox\Support;

/** A monotonic clock (nanoseconds, like `hrtime(true)`) that only moves when a test says so. */
final class StepClock
{
    private int $ns = 1_000_000_000;

    public function now(): int
    {
        return $this->ns;
    }

    public function advance(float $seconds): void
    {
        $this->ns += (int) round($seconds * 1_000_000_000);
    }
}
