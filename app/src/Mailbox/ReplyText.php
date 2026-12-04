<?php

namespace App\Mailbox;

/**
 * Makes text that a mail server sent safe to store, log, print and show.
 * A hostile server controls every byte of its replies, so each reply passes through here before it goes anywhere.
 */
final class ReplyText
{
    /** Length of the column `verify.text`. */
    public const MAX_LENGTH = 300;

    /** Removes control and format characters (escape sequences, line breaks, bidi overrides) and line separators. */
    public static function clean(string $text): string
    {
        // Invalid UTF-8 makes the Unicode pattern fail; keep printable ASCII then.
        return preg_replace('/[\p{C}\p{Zl}\p{Zp}]/u', '', $text) ?? preg_replace('/[^\x20-\x7e]/', '', $text) ?? '';
    }

    /** Cuts a clean text to at most `$max` characters. */
    public static function limit(string $text, int $max = self::MAX_LENGTH): string
    {
        return mb_substr($text, 0, $max);
    }
}
