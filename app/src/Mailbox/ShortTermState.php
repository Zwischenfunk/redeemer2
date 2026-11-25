<?php

namespace App\Mailbox;

/**
 * The short-term memory of one browser session: recent answers, the "check is running" marker and the greylist wait.
 * It protects remote mail servers from repeated probes of the same address. The command line has no such memory.
 */
interface ShortTermState
{
    /** @return int|null Unix timestamp until which the address must not be probed; null when there is no wait */
    public function greylistUntil(string $address): ?int;

    public function holdGreylist(string $address, int $until): void;

    public function result(string $address): ?ShortTermResult;

    public function remember(string $address, ShortTermResult $result): void;

    /** Writes the state and releases the session lock, so that other requests of the member are not blocked during a probe. */
    public function save(): void;
}
