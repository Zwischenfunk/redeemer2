<?php

namespace App\Mailbox;

/** An answer that the short-term memory of one browser session keeps: a result, or the marker "check is running" (code 001). */
final readonly class ShortTermResult
{
    public function __construct(
        /** Unix timestamp; the answer is no longer used from this second on. */
        public int $until,
        /** The text is the line as shown, without the prefix "Cached: ". */
        public Verdict $verdict,
    ) {
    }
}
