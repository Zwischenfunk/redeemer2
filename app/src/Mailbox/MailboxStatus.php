<?php

namespace App\Mailbox;

/**
 * The answer for one address, in the shape of the legacy `verifymail.php` JSON (reference state 2cb614b).
 *
 * All values are strings except `formatvalidation`: the legacy JS compares `code` with strict string literals.
 * `code` has three digits ("250", "001", "000"); `ca` is the catch-all probe reply code ("0" = not probed, "250" = catch-all).
 */
final readonly class MailboxStatus
{
    /**
     * Version of the status contract: the fields, codes, wait windows and error answers in docs/paritaet.md 7.4.
     * Version 1 is the legacy `verifymail.php` (MAIL-01..06); version 2 adds the deviations A-8 to A-12.
     * The JSON keeps the six legacy keys, so the version is in the header {@see CONTRACT_HEADER} and in the command help.
     */
    public const CONTRACT_VERSION = '2';

    /** HTTP response header of the browser endpoint that carries {@see CONTRACT_VERSION}. */
    public const CONTRACT_HEADER = 'Mailbox-Status-Contract';

    public function __construct(
        public string $mail,
        public string $code,
        public bool $formatvalidation,
        public string $verbose,
        public string $id,
        public string $ca,
    ) {
    }

    /** @return array{mail: string, code: string, formatvalidation: bool, verbose: string, id: string, ca: string} in contract order */
    public function toArray(): array
    {
        return [
            'mail' => $this->mail,
            'code' => $this->code,
            'formatvalidation' => $this->formatvalidation,
            'verbose' => $this->verbose,
            'id' => $this->id,
            'ca' => $this->ca,
        ];
    }
}
