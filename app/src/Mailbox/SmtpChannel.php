<?php

namespace App\Mailbox;

/** One open SMTP connection, as the probe sees it: lines in, lines out. Implementations own the raw socket I/O. */
interface SmtpChannel
{
    /** Longest line a server may send, line ending included (RFC 5321 §4.5.3.1.5). */
    public const MAX_LINE_OCTETS = 512;

    /**
     * Reads the next line of the server.
     *
     * @param int $deadlineNs absolute limit on the {@see Nanoseconds::now()} clock; the whole call, not each byte, must end by then
     *
     * @return string the line without its line ending
     *
     * @throws SmtpFailure on timeout, end of stream or a line longer than {@see MAX_LINE_OCTETS}
     */
    public function readLine(int $deadlineNs): string;

    /**
     * Sends one command line; the implementation appends the line ending.
     *
     * @throws SmtpFailure when the connection does not take the data
     */
    public function writeLine(string $command): void;

    /** Closes the connection. Safe to call more than once. */
    public function close(): void;
}
