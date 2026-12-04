<?php

namespace App\Mailbox;

/**
 * What is known about one recipient: the answer of a probe, as the probe returns it, as the database stores it and as
 * the session remembers it. The JSON answer ({@see MailboxStatus}) has other names for these values.
 *
 * `code` is the three-digit SMTP reply code, or one of the own codes in {@see ResultCode}.
 * `text` is the reply line (the code included, control characters removed) or the failure reason.
 * `catchAll` is the reply code for a made-up recipient of the domain ("250" = catch-all), "0" when not probed.
 */
final readonly class Verdict
{
    public function __construct(
        public string $code,
        public string $text,
        public string $catchAll = ResultCode::CATCH_ALL_NOT_PROBED,
    ) {
    }
}
