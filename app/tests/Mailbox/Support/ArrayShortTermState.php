<?php

namespace App\Tests\Mailbox\Support;

use App\Mailbox\ShortTermResult;
use App\Mailbox\ShortTermState;

/** The short-term memory of a session in an array, with a count of `save()` calls. */
final class ArrayShortTermState implements ShortTermState
{
    /** @var array<string, int> */
    public array $waits = [];

    /** @var array<string, ShortTermResult> */
    public array $results = [];

    public int $saves = 0;

    public function __construct(private readonly ?CallLog $log = null)
    {
    }

    public function greylistUntil(string $address): ?int
    {
        return $this->waits[$address] ?? null;
    }

    public function holdGreylist(string $address, int $until): void
    {
        $this->log?->add('state.hold');
        $this->waits[$address] = $until;
    }

    public function result(string $address): ?ShortTermResult
    {
        return $this->results[$address] ?? null;
    }

    public function remember(string $address, ShortTermResult $result): void
    {
        $this->log?->add('state.remember '.$result->verdict->code);
        $this->results[$address] = $result;
    }

    public function save(): void
    {
        ++$this->saves;
        $this->log?->add('state.save');
    }
}
