<?php

namespace App\Mailbox;

/**
 * A recipient address that is safe to use as a lookup key and in SMTP commands.
 *
 * Only {@see parse()} creates one. Beyond PHP's own e-mail check it requires printable ASCII, no angle brackets
 * or double quotes (which would alter `RCPT TO:<…>`), no IP-literal or numeric-only domain, and the RFC 5321
 * length limits (254 octets in total, 64 in the local part, 253 in the domain). Anything else is "falsches Format".
 */
final readonly class MailboxAddress
{
    private const MAX_LENGTH = 254;
    private const MAX_LOCAL_LENGTH = 64;
    private const MAX_DOMAIN_LENGTH = 253;

    private function __construct(
        /** The exact string that was validated; it is also the cache key (no trimming, no case folding). */
        public string $value,
        public string $domain,
    ) {
    }

    /** @return self|null null when the text is not a plain mailbox address */
    public static function parse(string $address): ?self
    {
        if (strlen($address) > self::MAX_LENGTH
            || 1 !== preg_match('/\A[\x21-\x7e]+\z/', $address)
            || false !== strpbrk($address, '<>"')
            || false === filter_var($address, FILTER_VALIDATE_EMAIL)
        ) {
            return null;
        }
        $at = (int) strrpos($address, '@');
        $local = substr($address, 0, $at);
        $domain = substr($address, $at + 1);
        $lastLabel = substr((string) strrchr('.'.$domain, '.'), 1);
        if (strlen($local) > self::MAX_LOCAL_LENGTH
            || strlen($domain) > self::MAX_DOMAIN_LENGTH
            || '[' === $domain[0]
            || ctype_digit($lastLabel)
        ) {
            return null;
        }

        return new self($address, $domain);
    }
}
