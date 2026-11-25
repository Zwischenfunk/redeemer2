<?php

namespace App\Mailbox;

/** The long-term memory of probe answers, so that a mailbox is not probed again for weeks. Keyed by the exact address. */
interface VerifyCache
{
    /** @return CachedVerdict|null null when the address was never stored or the row is unusable */
    public function find(string $address): ?CachedVerdict;

    /** Creates or replaces the answer for an address and sets the time of the check to now. */
    public function store(string $address, string $code, string $catchAll, string $text): void;
}
