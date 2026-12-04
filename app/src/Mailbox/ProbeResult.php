<?php

namespace App\Mailbox;

/**
 * What the mail server of a domain said about one recipient.
 *
 * `code` is the three-digit SMTP reply code, or one of the probe's own codes in {@see ResultCode} (994, 996, 998, 999).
 * `text` is the reply line (the code included, control characters removed) or the failure reason.
 * `catchAll` is the reply code for a made-up recipient of the domain ("250" = catch-all), "0" when not probed.
 */
final readonly class ProbeResult
{
    public function __construct(
        public string $code,
        public string $text,
        public string $catchAll = ResultCode::CATCH_ALL_NOT_PROBED,
    ) {
    }
}
