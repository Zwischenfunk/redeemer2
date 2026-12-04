<?php

namespace App\Tests\Mailbox\Support;

use App\Mailbox\SmtpChannel;
use App\Mailbox\SmtpConnector;
use App\Mailbox\SmtpFailure;

/** Hands out scripted servers by "ip:port"; every other target refuses the connection. Nothing touches the network. */
final class ScriptedConnector implements SmtpConnector
{
    /** @var list<string> "ip:port" of every attempt, in order */
    public array $attempts = [];

    /** @param array<string, SmtpChannel|string> $targets a channel to hand out, or the failure reason to throw */
    public function __construct(private readonly array $targets = [])
    {
    }

    public function connect(string $ip, int $port, float $timeout): SmtpChannel
    {
        $target = $ip.':'.$port;
        $this->attempts[] = $target;
        $answer = $this->targets[$target] ?? 'connection refused';
        if (is_string($answer)) {
            throw new SmtpFailure($answer);
        }

        return $answer;
    }
}
