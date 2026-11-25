<?php

namespace App\Mailbox;

/** Asks the mail server of a recipient's domain whether it accepts the recipient. Never sends a message. */
interface RecipientProbe
{
    /**
     * @param \Closure(string): void|null $trace receives the connection events and the SMTP dialogue line by line
     */
    public function probe(MailboxAddress $address, ?\Closure $trace = null): ProbeResult;
}
