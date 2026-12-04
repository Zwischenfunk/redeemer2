<?php

namespace App\Tests\Mailbox;

use App\Mailbox\Nanoseconds;
use App\Mailbox\SmtpFailure;
use App\Mailbox\StreamSmtpChannel;
use PHPUnit\Framework\TestCase;

/** PAR-MAIL-04: the socket side of the probe, tested over a local socket pair (no network). */
final class StreamSmtpChannelTest extends TestCase
{
    /** @var resource the end that plays the mail server */
    private $server;

    private StreamSmtpChannel $channel;

    protected function setUp(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertNotFalse($pair);
        [$client, $this->server] = $pair;
        $this->channel = new StreamSmtpChannel($client);
    }

    private static function in(float $seconds): int
    {
        return Nanoseconds::now() + Nanoseconds::fromSeconds($seconds);
    }

    public function testReadsLinesAndStripsTheLineEnding(): void
    {
        fwrite($this->server, "220-mx.example.net ESMTP\r\n220 ready\r\n");

        self::assertSame('220-mx.example.net ESMTP', $this->channel->readLine(self::in(1)));
        self::assertSame('220 ready', $this->channel->readLine(self::in(1)));
    }

    public function testBareLineFeedEndsALine(): void
    {
        fwrite($this->server, "250 ok\n");

        self::assertSame('250 ok', $this->channel->readLine(self::in(1)));
    }

    public function testLinesThatSpanSeveralReadsAreAssembled(): void
    {
        $lines = [str_repeat('a', 500), str_repeat('b', 500), str_repeat('c', 500)];
        fwrite($this->server, implode("\r\n", $lines)."\r\n");

        foreach ($lines as $line) {
            self::assertSame($line, $this->channel->readLine(self::in(1)));
        }
    }

    public function testLineWithTheMaximumLengthIsAccepted(): void
    {
        fwrite($this->server, str_repeat('x', 510)."\r\n");

        self::assertSame(str_repeat('x', 510), $this->channel->readLine(self::in(1)));
    }

    public function testLineLongerThanTheLimitIsRefusedWithLineEnding(): void
    {
        fwrite($this->server, str_repeat('x', 511)."\r\n");

        $this->expectException(SmtpFailure::class);
        $this->expectExceptionMessage('too long');

        $this->channel->readLine(self::in(1));
    }

    /** A server that never ends its line cannot make the channel buffer without bound or wait for the deadline. */
    public function testLineWithoutLineEndingIsRefusedAtTheLimit(): void
    {
        fwrite($this->server, str_repeat('x', 600));
        $start = hrtime(true);

        try {
            $this->channel->readLine(self::in(5));
            self::fail('The overlong line was accepted.');
        } catch (SmtpFailure $failure) {
            self::assertStringContainsString('too long', $failure->getMessage());
            self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        }
    }

    public function testSilentServerEndsAtTheDeadline(): void
    {
        $start = hrtime(true);

        try {
            $this->channel->readLine(self::in(0.15));
            self::fail('The read did not time out.');
        } catch (SmtpFailure $failure) {
            self::assertStringContainsString('in time', $failure->getMessage());
            $elapsed = (hrtime(true) - $start) / 1e9;
            self::assertGreaterThan(0.1, $elapsed);
            self::assertLessThan(1.5, $elapsed);
        }
    }

    /** The deadline is absolute: a partial line does not restart the wait. */
    public function testPartialLineDoesNotExtendTheDeadline(): void
    {
        fwrite($this->server, '250 partial');
        $start = hrtime(true);

        try {
            $this->channel->readLine(self::in(0.15));
            self::fail('The read did not time out.');
        } catch (SmtpFailure) {
            self::assertLessThan(1.5, (hrtime(true) - $start) / 1e9);
        }
    }

    public function testDeadlineInThePastFailsWithoutWaiting(): void
    {
        $start = hrtime(true);

        try {
            $this->channel->readLine(hrtime(true) - 1);
            self::fail('The read did not time out.');
        } catch (SmtpFailure) {
            self::assertLessThan(0.5, (hrtime(true) - $start) / 1e9);
        }
    }

    public function testClosedConnectionDeliversBufferedLinesFirstThenEndsTheStream(): void
    {
        fwrite($this->server, "221 bye\r\n");
        fclose($this->server);

        self::assertSame('221 bye', $this->channel->readLine(self::in(1)));
        $this->expectException(SmtpFailure::class);
        $this->expectExceptionMessage('closed');

        $this->channel->readLine(self::in(1));
    }

    public function testWriteAppendsTheLineEnding(): void
    {
        $this->channel->writeLine('HELO example.test');

        self::assertSame("HELO example.test\r\n", fread($this->server, 100));
    }

    public function testWriteToAClosedConnectionFails(): void
    {
        fclose($this->server);

        $this->expectException(SmtpFailure::class);

        $this->channel->writeLine('QUIT');
    }

    public function testClosedChannelRefusesFurtherUseAndCloseIsRepeatable(): void
    {
        $this->channel->close();
        $this->channel->close();

        $this->expectException(SmtpFailure::class);

        $this->channel->readLine(self::in(1));
    }
}
