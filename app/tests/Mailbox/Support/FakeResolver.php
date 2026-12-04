<?php

namespace App\Tests\Mailbox\Support;

use App\Mailbox\MailRoutes;
use App\Mailbox\MxResolver;

/**
 * Answers every domain with the routes it was built with and remembers what was asked.
 * With a clock, every lookup takes `$seconds`, also past the deadline (a resolver that does not keep its limit).
 */
final class FakeResolver implements MxResolver
{
    /** @var list<string> */
    public array $requested = [];

    /** @var list<int> the deadline of every call, in order */
    public array $deadlines = [];

    public function __construct(
        private readonly MailRoutes $routes,
        private readonly ?StepClock $clock = null,
        private readonly float $seconds = 0.0,
    ) {
    }

    public function resolve(string $domain, int $deadlineNs): MailRoutes
    {
        $this->requested[] = $domain;
        $this->deadlines[] = $deadlineNs;
        $this->clock?->advance($this->seconds);

        return $this->routes;
    }
}
