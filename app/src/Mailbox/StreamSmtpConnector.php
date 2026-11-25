<?php

namespace App\Mailbox;

/**
 * Opens TCP connections to mail hosts. Every target passes the {@see PublicNetworkGuard} first, so internal
 * networks are never dialled, whatever DNS or the caller says. It takes IP literals only: a host name would be
 * resolved again by the system and could point somewhere else than the address the guard checked.
 */
final class StreamSmtpConnector implements SmtpConnector
{
    public function __construct(private readonly PublicNetworkGuard $guard)
    {
    }

    public function connect(string $ip, int $port, float $timeout): SmtpChannel
    {
        $public = $this->guard->canonicalPublic($ip);
        if (null === $public) {
            throw new SmtpFailure('the target is not a public address');
        }

        $host = str_contains($public, ':') ? '['.$public.']' : $public;
        $stream = @stream_socket_client('tcp://'.$host.':'.$port, $errorCode, $error, $timeout);
        if (false === $stream) {
            throw new SmtpFailure('connection failed: '.('' !== $error ? $error : 'error '.$errorCode));
        }

        return new StreamSmtpChannel($stream);
    }
}
