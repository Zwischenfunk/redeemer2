<?php

namespace App\Tests\Mailbox\Support;

use Psr\Clock\ClockInterface;

/** A wall clock that only moves when a test says so. */
final class FixedClock implements ClockInterface
{
    private \DateTimeImmutable $now;

    public function __construct(string $at = '2026-03-10 12:00:00 UTC')
    {
        $this->now = new \DateTimeImmutable($at);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function timestamp(): int
    {
        return $this->now->getTimestamp();
    }

    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify(sprintf('%+d seconds', $seconds));
    }
}
