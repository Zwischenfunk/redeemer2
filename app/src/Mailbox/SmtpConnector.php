<?php

namespace App\Mailbox;

/** Opens SMTP connections. The only place that may touch the network; it dials IP literals, never host names. */
interface SmtpConnector
{
    /**
     * @param string $ip IP literal of a mail host; the connector refuses addresses that are not public
     * @param float $timeout seconds to wait for the TCP handshake
     *
     * @throws SmtpFailure when the target is refused or the connection cannot be opened
     */
    public function connect(string $ip, int $port, float $timeout): SmtpChannel;
}
