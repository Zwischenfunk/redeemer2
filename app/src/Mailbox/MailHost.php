<?php

namespace App\Mailbox;

/** A mail host of a domain with the public addresses the probe may dial. */
final readonly class MailHost
{
    /** @param list<string> $ips canonical public IP literals in dial order (IPv4 first); the name is for logs and traces only */
    public function __construct(
        public string $name,
        public array $ips,
    ) {
    }
}
