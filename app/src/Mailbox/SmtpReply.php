<?php

namespace App\Mailbox;

/** One complete reply of an SMTP server: the code all its lines share and the text of each line. */
final readonly class SmtpReply
{
    /** @param non-empty-list<string> $lines the text after the code, one entry per reply line */
    public function __construct(
        public string $code,
        public array $lines,
    ) {
    }

    /** The reply as one line: the code, then the text of every line separated by a blank. */
    public function line(): string
    {
        return rtrim($this->code.' '.implode(' ', $this->lines));
    }
}
