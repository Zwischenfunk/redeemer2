<?php

namespace App\Mailbox;

/** Where to deliver mail for a domain, or why there is no way to do so. */
final readonly class MailRoutes
{
    /** Most mail hosts a probe looks at: the preferred ones; every further host would only add DNS and connect time. */
    public const MAX_HOSTS = 5;

    /** Most addresses a probe dials per mail host; a host with more addresses is a load-balanced set of equals. */
    public const MAX_ADDRESSES_PER_HOST = 2;

    /** @param list<MailHost> $hosts in order of MX preference; empty when the lookup failed */
    private function __construct(
        public array $hosts,
        public string $failureCode,
        public string $failureText,
    ) {
    }

    /** @param non-empty-list<MailHost> $hosts */
    public static function to(array $hosts): self
    {
        return new self($hosts, '', '');
    }

    /** {@see ResultCode::NO_MAIL_HOST}: the domain has no MX records and does not resolve, or its null MX says it takes no mail. */
    public static function noMailHost(string $reason): self
    {
        return new self([], ResultCode::NO_MAIL_HOST, $reason);
    }

    /** {@see ResultCode::NO_DIALABLE_ADDRESS}: the domain names mail hosts, but none has an address the probe may dial. */
    public static function noDialableAddress(string $reason): self
    {
        return new self([], ResultCode::NO_DIALABLE_ADDRESS, $reason);
    }

    public function failed(): bool
    {
        return '' !== $this->failureCode;
    }
}
