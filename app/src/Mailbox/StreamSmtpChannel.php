<?php

namespace App\Mailbox;

/**
 * An SMTP connection over a PHP stream. Reads wait with `stream_select` until an absolute deadline, so a server
 * that sends one byte at a time cannot stretch the wait; lines are cut at LF (CR before it is dropped) and the
 * buffer never holds more than one line limit plus one read.
 */
final class StreamSmtpChannel implements SmtpChannel
{
    /** Bytes taken from the socket per read. */
    private const CHUNK_OCTETS = 1024;

    /** A command is a few dozen octets; a peer that does not take it within this time is gone. */
    private const WRITE_SECONDS = 5.0;

    /** @var resource|null */
    private $stream;

    private string $buffer = '';

    /** @param resource $stream an open, connected stream */
    public function __construct($stream)
    {
        stream_set_blocking($stream, false);
        $this->stream = $stream;
    }

    public function readLine(int $deadlineNs): string
    {
        while (true) {
            $end = strpos($this->buffer, "\n");
            if (false !== $end) {
                if ($end + 1 > self::MAX_LINE_OCTETS) {
                    throw new SmtpFailure('a line from the server is too long');
                }
                $line = substr($this->buffer, 0, $end);
                $this->buffer = substr($this->buffer, $end + 1);

                return str_ends_with($line, "\r") ? substr($line, 0, -1) : $line;
            }
            if (strlen($this->buffer) >= self::MAX_LINE_OCTETS) {
                throw new SmtpFailure('a line from the server is too long');
            }
            $this->fill($deadlineNs);
        }
    }

    public function writeLine(string $command): void
    {
        $stream = $this->open();
        $data = $command."\r\n";
        $deadlineNs = Nanoseconds::now() + Nanoseconds::fromSeconds(self::WRITE_SECONDS);
        while ('' !== $data) {
            $written = @fwrite($stream, $data);
            if (false === $written) {
                throw new SmtpFailure('the connection does not take data');
            }
            $data = (string) substr($data, $written);
            if ('' !== $data) {
                $this->wait($stream, false, $deadlineNs);
            }
        }
    }

    public function close(): void
    {
        if (null !== $this->stream) {
            @fclose($this->stream);
            $this->stream = null;
        }
    }

    /** @throws SmtpFailure on timeout or end of stream */
    private function fill(int $deadlineNs): void
    {
        $stream = $this->open();
        $this->wait($stream, true, $deadlineNs);
        $chunk = @fread($stream, self::CHUNK_OCTETS);
        if (false === $chunk || ('' === $chunk && feof($stream))) {
            throw new SmtpFailure('the server closed the connection');
        }
        $this->buffer .= $chunk;
    }

    /**
     * @param resource $stream
     *
     * @throws SmtpFailure when the stream is not ready before the deadline
     */
    private function wait($stream, bool $forReading, int $deadlineNs): void
    {
        $remainingNs = $deadlineNs - Nanoseconds::now();
        if ($remainingNs <= 0) {
            throw new SmtpFailure('the server did not answer in time');
        }
        $read = $forReading ? [$stream] : null;
        $write = $forReading ? null : [$stream];
        $except = null;
        [$seconds, $microseconds] = Nanoseconds::toSecondsAndMicroseconds($remainingNs);
        $ready = @stream_select($read, $write, $except, $seconds, $microseconds);
        if (false === $ready) {
            throw new SmtpFailure('waiting for the server failed');
        }
        if (0 === $ready) {
            throw new SmtpFailure('the server did not answer in time');
        }
    }

    /**
     * @return resource
     *
     * @throws SmtpFailure after {@see close()}
     */
    private function open()
    {
        return $this->stream ?? throw new SmtpFailure('the connection is closed');
    }
}
