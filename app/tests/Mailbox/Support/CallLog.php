<?php

namespace App\Tests\Mailbox\Support;

/** An ordered record of what the collaborators of a test were asked to do, to prove "A happens before B". */
final class CallLog
{
    /** @var list<string> */
    public array $events = [];

    public function add(string $event): void
    {
        $this->events[] = $event;
    }
}
