<?php

namespace App\Tests\Mailbox\Support;

use App\Mailbox\CachedVerdict;
use App\Mailbox\Verdict;
use App\Mailbox\VerifyCache;

/** The database cache in memory. `stored` keeps every write so that a test sees what would reach the table. */
final class FakeVerifyCache implements VerifyCache
{
    /** @var array<string, CachedVerdict> */
    private array $rows = [];

    /** @var list<array{string, string, string, string}> address, code, catch-all code and text of every `store()` call */
    public array $stored = [];

    public int $lookups = 0;

    public function __construct(private readonly ?CallLog $log = null)
    {
    }

    public function put(string $address, CachedVerdict $verdict): void
    {
        $this->rows[$address] = $verdict;
    }

    public function find(string $address): ?CachedVerdict
    {
        ++$this->lookups;
        $this->log?->add('cache.find');

        return $this->rows[$address] ?? null;
    }

    public function store(string $address, Verdict $verdict): void
    {
        $this->log?->add('cache.store');
        $this->stored[] = [$address, $verdict->code, $verdict->catchAll, $verdict->text];
    }
}
