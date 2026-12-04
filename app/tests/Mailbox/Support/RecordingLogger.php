<?php

namespace App\Tests\Mailbox\Support;

use Psr\Log\AbstractLogger;

/** Keeps what a service logged so a test can check that nothing but domain and code was written. */
final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string, array<mixed>}> level, message and context of every record */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [(string) $level, (string) $message, $context];
    }
}
