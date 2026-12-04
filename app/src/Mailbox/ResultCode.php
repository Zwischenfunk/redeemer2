<?php

namespace App\Mailbox;

/**
 * The result codes of the status contract (PAR-MAIL-02) that the application makes up itself, and the rules that tell
 * them apart from the reply codes of a mail server. A result code is a three-digit string, because the browser
 * script compares strict string literals. A server reply code (2xx to 5xx) is passed on as it is.
 *
 * The legacy codes 002, 995 and 997 are not here: nothing produces them, only the browser script still maps them.
 */
final class ResultCode
{
    /** The input is not a valid address. It is never stored. */
    public const BAD_FORMAT = '000';

    /** A check of the address is running in this session. Only the short-term memory holds it. */
    public const PENDING = '001';

    /** The session waits after a greylist answer and does not probe the address. */
    public const GREYLIST_WAIT = '498';

    /** The server replied, and the reply text says that the mailbox does not exist. */
    public const MAILBOX_MISSING = '499';

    /** The domain has no mail host: no MX record and no address, or a null MX. */
    public const NO_MAIL_HOST = '994';

    /** The domain names mail hosts, but none has an address the probe may dial. */
    public const NO_DIALABLE_ADDRESS = '996';

    /** Every connection attempt failed. */
    public const CONNECT_FAILED = '998';

    /** The dialogue broke off, or the peer did not speak SMTP. */
    public const DIALOGUE_FAILED = '999';

    /** Value of `ca` when the catch-all probe did not run. Otherwise `ca` is the server reply code of that probe. */
    public const CATCH_ALL_NOT_PROBED = '0';

    /** Server replies that mean "try again later" for a recipient: greylisting, which says nothing about the mailbox. */
    private const GREYLIST_REPLIES = ['450', '451', '452', '454'];

    /**
     * True when the code has the form of a mail server reply (2xx to 5xx), false for the probe failures (994 to 999),
     * 000, 001 and any other text. 498 and 499 are in the reply range; the probe never returns them as its own codes.
     */
    public static function isServerReply(string $code): bool
    {
        return 1 === preg_match('/\A[2-5]\d{2}\z/D', $code);
    }

    /** True for the server replies that greylisting uses. The checker also treats the text "greylist" as greylisting. */
    public static function isGreylistReply(string $code): bool
    {
        return in_array($code, self::GREYLIST_REPLIES, true);
    }
}
