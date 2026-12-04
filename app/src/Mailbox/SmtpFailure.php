<?php

namespace App\Mailbox;

/** A transport-level failure of one SMTP attempt: connection, time limit, size limit or a reply that is not SMTP. */
final class SmtpFailure extends \RuntimeException
{
}
