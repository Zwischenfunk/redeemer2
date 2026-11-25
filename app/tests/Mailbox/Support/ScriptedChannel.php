<?php

namespace App\Tests\Mailbox\Support;

use App\Mailbox\SmtpChannel;
use App\Mailbox\SmtpFailure;

/**
 * A mail server that follows a script: it greets, then answers the expected commands in order.
 * A command that is not the next expected one is a test error, never silently accepted.
 */
final class ScriptedChannel implements SmtpChannel
{
    /** @var list<string> every command the probe wrote, in order */
    public array $written = [];
    public bool $closed = false;

    /** @var list<string> */
    private array $inbox;

    /**
     * @param list<string> $greeting lines sent on connect
     * @param list<array{string, list<string>}> $script expected command and the reply lines that follow it
     * @param float $secondsPerLine time a line takes to arrive (needs a clock); a line that arrives after the deadline is a timeout
     */
    public function __construct(
        array $greeting,
        private array $script = [],
        private readonly ?StepClock $clock = null,
        private readonly float $secondsPerLine = 0.0,
    ) {
        $this->inbox = $greeting;
    }

    public function readLine(int $deadlineNs): string
    {
        if ([] === $this->inbox) {
            throw new SmtpFailure('the server sent nothing before the time limit');
        }
        if (null !== $this->clock && $this->secondsPerLine > 0) {
            $this->clock->advance($this->secondsPerLine);
            if ($this->clock->now() > $deadlineNs) {
                throw new SmtpFailure('the server was too slow');
            }
        }

        return array_shift($this->inbox);
    }

    public function writeLine(string $command): void
    {
        $this->written[] = $command;
        $next = array_shift($this->script);
        if (null === $next || $next[0] !== $command) {
            throw new \LogicException(sprintf('Unexpected command "%s", the script expects "%s".', $command, $next[0] ?? '(nothing)'));
        }
        array_push($this->inbox, ...$next[1]);
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
