<?php

namespace App\Mailbox;

/** Finds the mail hosts of a domain. Implementations answer from DNS only and return public addresses only. */
interface MxResolver
{
    /**
     * @param string $domain domain part of a validated {@see MailboxAddress}
     * @param int $deadlineNs absolute limit on the {@see Nanoseconds::now()} clock; all lookups end by then
     */
    public function resolve(string $domain, int $deadlineNs): MailRoutes;
}
