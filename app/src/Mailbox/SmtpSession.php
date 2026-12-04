<?php

namespace App\Mailbox;

/**
 * One SMTP dialogue on an open channel. This is the only code that reads from and writes to the channel,
 * so the rules that protect the probe from a hostile or broken server live here:
 * a time limit for each line and for the whole dialogue, size limits for lines, replies and the session,
 * and a list of the few commands the probe may send.
 *
 * @internal part of {@see SmtpRecipientProbe}
 */
final class SmtpSession
{
    /** Longest wait for one line of the server. */
    public const READ_SECONDS = 10.0;

    /** RFC 5321 allows 512 octets per reply line; the line ending takes two of them. */
    private const MAX_LINE_OCTETS = SmtpChannel::MAX_LINE_OCTETS - 2;

    private const MAX_REPLY_LINES = 32;

    private const MAX_SESSION_OCTETS = 16384;

    /**
     * The commands the probe may send. A recipient probe never needs more, and this keeps every other verb
     * (DATA, BDAT, VRFY, EXPN, AUTH, STARTTLS) and any line break or NUL out of the connection.
     */
    private const COMMAND = '/\A(?:HELO [A-Za-z0-9.-]{1,253}|(?:MAIL FROM|RCPT TO):<[\x21-\x3b\x3d\x3f-\x7e]{1,254}>|RSET|QUIT)\z/';

    /** SMTP reply lines: code 2xx to 5xx, then a blank (last line) or a hyphen (more lines follow), then the text. */
    private const REPLY_LINE = '/\A([2-5]\d{2})(?:([ -])(.*))?\z/';

    private int $received = 0;

    /** @param \Closure(string): void $trace receives every line sent and received */
    public function __construct(
        private readonly SmtpChannel $channel,
        private readonly \Closure $monotonicNs,
        private readonly int $deadlineNs,
        private readonly \Closure $trace,
    ) {
    }

    /**
     * @throws \LogicException for a command outside the allow-list, which is a bug of the caller, not of the server
     * @throws SmtpFailure when the connection does not take the data
     */
    public function send(string $command): void
    {
        if (1 !== preg_match(self::COMMAND, $command)) {
            throw new \LogicException('The recipient probe may not send this SMTP command.');
        }
        ($this->trace)('> '.$command);
        $this->channel->writeLine($command);
    }

    /** @throws SmtpFailure on a time or size limit, a reply that is not SMTP or codes that differ within one reply */
    public function reply(): SmtpReply
    {
        $code = null;
        $lines = [];
        do {
            $line = $this->channel->readLine($this->readDeadline());
            ($this->trace)('< '.$line);
            $this->count($line);
            if (1 !== preg_match(self::REPLY_LINE, $line, $match)) {
                throw new SmtpFailure('the reply is not SMTP: '.ReplyText::limit(ReplyText::clean($line), 80));
            }
            if (null !== $code && $match[1] !== $code) {
                throw new SmtpFailure('the reply codes differ within one reply');
            }
            $code = $match[1];
            $lines[] = $match[3] ?? '';
            if (count($lines) > self::MAX_REPLY_LINES) {
                throw new SmtpFailure('the reply has too many lines');
            }
        } while ('-' === ($match[2] ?? ' '));

        return new SmtpReply($code, $lines);
    }

    /** Says goodbye if the connection still takes it, then closes. Never throws for a broken connection. */
    public function end(): void
    {
        try {
            $this->send('QUIT');
        } catch (SmtpFailure) {
            // The connection is gone already; closing is all that is left.
        } finally {
            $this->channel->close();
        }
    }

    private function readDeadline(): int
    {
        return min(($this->monotonicNs)() + Nanoseconds::fromSeconds(self::READ_SECONDS), $this->deadlineNs);
    }

    private function count(string $line): void
    {
        $octets = strlen($line);
        if ($octets > self::MAX_LINE_OCTETS) {
            throw new SmtpFailure('a reply line is too long');
        }
        $this->received += $octets + 2;
        if ($this->received > self::MAX_SESSION_OCTETS) {
            throw new SmtpFailure('the server sent too much data');
        }
    }
}
