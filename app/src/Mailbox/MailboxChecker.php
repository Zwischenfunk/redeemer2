<?php

namespace App\Mailbox;

use Psr\Clock\ClockInterface;

/**
 * Answers "does this mailbox exist?" for one address. The browser endpoint and the command line both call this class.
 *
 * Order of the answers (as in the legacy script, reference state 2cb614b):
 * 1. format (never stored), 2. greylist wait of the session (498), 3. short-term memory of the session (5 min result,
 * 92 s "check is running"), 4. database cache (30 days), 5. SMTP probe, whose result is stored and remembered.
 * The session is released before the probe, because the probe can take up to 45 s and would block the member's
 * other requests otherwise.
 *
 * A greylist answer (450, 451, 452, 454, or text "greylist") says nothing about the mailbox. It is not stored; the session
 * must wait 15 minutes before the address is probed again. All other results are stored, connection failures too.
 */
final class MailboxChecker
{
    /** A database row is fresh for this many days (legacy `SMTP_DAYS`). */
    public const CACHE_DAYS = 30;

    public const RESULT_SECONDS = 300;

    /** The marker outlives the hard limit of a probe ({@see SmtpRecipientProbe::CHECK_SECONDS}, DNS included); 92 s as in the legacy script. */
    public const PENDING_SECONDS = 92;

    public const GREYLIST_WAIT_SECONDS = 900;

    private const MAX_ID_LENGTH = 100;
    private const MAX_ADDRESS_ECHO_LENGTH = 254;
    private const PENDING_LINE = 'Prüfung läuft...';

    public function __construct(
        private readonly VerifyCache $cache,
        private readonly RecipientProbe $probe,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param string $address the text to check; it is the cache key, exactly as given
     * @param string $id opaque value of the caller (the id of a DOM element); returned cleaned and cut at 100 characters
     * @param bool $force ignore the database cache and probe (command line only; the browser never sets it)
     * @param ShortTermState|null $session short-term memory of the browser session; null on the command line
     * @param \Closure(string): void|null $trace receives the SMTP dialogue line by line (debug output)
     */
    public function check(string $address, string $id = '', bool $force = false, ?ShortTermState $session = null, ?\Closure $trace = null): MailboxStatus
    {
        $id = ReplyText::limit(ReplyText::clean($id), self::MAX_ID_LENGTH);
        $parsed = MailboxAddress::parse($address);
        if (null === $parsed) {
            // The echo must be valid UTF-8 for JSON, and the input is not trusted.
            return new MailboxStatus(ReplyText::limit(ReplyText::clean($address), self::MAX_ADDRESS_ECHO_LENGTH), ResultCode::BAD_FORMAT, false, 'falsches E-Mail Format', $id, ResultCode::CATCH_ALL_NOT_PROBED);
        }
        $mail = $parsed->value;
        $now = $this->now();

        $waitUntil = $session?->greylistUntil($mail);
        if (null !== $waitUntil && $waitUntil > $now) {
            return new MailboxStatus($mail, ResultCode::GREYLIST_WAIT, true, 'Greylist-Wartezeit: '.($waitUntil - $now).'sek', $id, ResultCode::CATCH_ALL_NOT_PROBED);
        }

        $remembered = $session?->result($mail);
        if (null !== $remembered && $remembered->until > $now) {
            $shown = $remembered->verdict;
            $verbose = ResultCode::PENDING === $shown->code ? $shown->text : 'Cached: '.$shown->text;

            return new MailboxStatus($mail, $shown->code, true, $verbose, $id, $shown->catchAll);
        }

        $row = $force ? null : $this->cache->find($mail);
        if (null !== $row && $row->ageSeconds < self::CACHE_DAYS * 86400) {
            $stored = $row->verdict;
            $session?->remember($mail, new ShortTermResult($now + self::RESULT_SECONDS, $stored));

            return new MailboxStatus($mail, $stored->code, true, $row->checkedOn.': '.$stored->text, $id, $stored->catchAll);
        }

        if (null !== $session) {
            $session->remember($mail, new ShortTermResult($now + self::PENDING_SECONDS, new Verdict(ResultCode::PENDING, self::PENDING_LINE, ResultCode::CATCH_ALL_NOT_PROBED)));
            $session->save();
        }

        return $this->probeAndRecord($parsed, $id, $session, $trace);
    }

    /** @param \Closure(string): void|null $trace */
    private function probeAndRecord(MailboxAddress $address, string $id, ?ShortTermState $session, ?\Closure $trace): MailboxStatus
    {
        $mail = $address->value;
        $result = $this->probe->probe($address, $trace);
        $line = ReplyText::clean($result->text);
        $code = $result->code;
        // Only a real SMTP reply can say that a mailbox is missing, not the probe's own failure codes.
        if (ResultCode::isServerReply($code) && self::saysMailboxIsMissing($line, $mail)) {
            $code = ResultCode::MAILBOX_MISSING;
        }

        $done = $this->now();
        if (ResultCode::isGreylistReply($code) || 1 === preg_match('/greylist/iD', $line)) {
            $session?->holdGreylist($mail, $done + self::GREYLIST_WAIT_SECONDS);
        } else {
            $this->cache->store($mail, new Verdict($code, ReplyText::limit(str_replace($mail, '', $line)), $result->catchAll));
        }

        $shown = ReplyText::limit($line);
        $session?->remember($mail, new ShortTermResult($done + self::RESULT_SECONDS, new Verdict($code, $shown, $result->catchAll)));

        return new MailboxStatus($mail, $code, true, $shown, $id, $result->catchAll);
    }

    /** The phrases of the legacy script; the address in the pattern is quoted, which the legacy script did not do. */
    private static function saysMailboxIsMissing(string $line, string $mail): bool
    {
        return 1 === preg_match(
            '/mailbox unavailable|user unknown|unkn?own user|mailbox not|does not exist|no mailbox by that name|Address invalid|Nosuchuser|User doesn\'t exist|address unknown|no such recipient|mailbox '
                .preg_quote($mail, '/').' unknown|no mailbox here by that name/iD',
            $line,
        );
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }
}
