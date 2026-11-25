<?php

namespace App\Tests\Mailbox\Support;

use App\Mailbox\MailboxAddress;
use App\Mailbox\ProbeResult;
use App\Mailbox\RecipientProbe;

/** A recipient probe that answers from a script and remembers what it was asked. It never opens a connection. */
final class ScriptedProbe implements RecipientProbe
{
    /** @var list<string> the addresses that were probed, in order */
    public array $probed = [];

    /**
     * @param ProbeResult|\Closure(MailboxAddress): ProbeResult $answer a fixed result, or a function that may also move a clock or inspect other fakes
     * @param list<string> $traceLines lines handed to the trace closure, like a real dialogue
     */
    public function __construct(
        private readonly ProbeResult|\Closure $answer,
        private readonly ?CallLog $log = null,
        private readonly array $traceLines = [],
    ) {
    }

    public function probe(MailboxAddress $address, ?\Closure $trace = null): ProbeResult
    {
        $this->log?->add('probe');
        $this->probed[] = $address->value;
        if (null !== $trace) {
            foreach ($this->traceLines as $line) {
                $trace($line);
            }
        }

        return $this->answer instanceof \Closure ? ($this->answer)($address) : $this->answer;
    }
}
