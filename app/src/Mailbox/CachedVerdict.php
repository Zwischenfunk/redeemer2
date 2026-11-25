<?php

namespace App\Mailbox;

/** A probe answer that the database remembers (table `verify`). The checker decides whether it is still fresh. */
final readonly class CachedVerdict
{
    public function __construct(
        /** Three digits ("250"); the column is a number, so the adapter pads it. */
        public string $code,
        /** Reply code of the catch-all probe ("0", "250", "550"). */
        public string $catchAll,
        /** The reply line as it was stored: code included, address removed. */
        public string $text,
        /** Day of the check as `dd.mm.yyyy`, for the status text. */
        public string $checkedOn,
        /** Seconds between the check and now, measured by the database clock. */
        public int $ageSeconds,
    ) {
    }
}
