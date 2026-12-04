<?php

namespace App\Tests\Mailbox;

use App\Mailbox\PublicNetworkGuard;
use App\Mailbox\SmtpFailure;
use App\Mailbox\StreamSmtpConnector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PAR-MAIL-04: the connector is the last line of defence against dialling internal targets (SSRF).
 * No test dials a public host; the success path of a real connection is covered by the channel tests only.
 */
final class StreamSmtpConnectorTest extends TestCase
{
    /** @var resource */
    private $listener;

    private int $port;

    protected function setUp(): void
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($listener, (string) $error);
        $this->listener = $listener;
        stream_set_blocking($this->listener, false);
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($this->listener, false), ':'), 1);
    }

    protected function tearDown(): void
    {
        fclose($this->listener);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedTargets(): iterable
    {
        yield 'IPv4 loopback' => ['127.0.0.1'];
        yield 'IPv4 loopback in short form' => ['127.1'];
        yield 'IPv4 loopback as a number' => ['2130706433'];
        yield 'IPv6 loopback' => ['::1'];
        yield 'IPv6 loopback in brackets' => ['[::1]'];
        yield 'host name that means loopback' => ['localhost'];
        yield 'private IPv4' => ['10.255.255.1'];
        yield 'link-local IPv4 (cloud metadata)' => ['169.254.169.254'];
        yield 'unique local IPv6' => ['fd00::1'];
        yield 'IPv4-mapped loopback' => ['::ffff:127.0.0.1'];
        yield 'empty' => [''];
    }

    #[DataProvider('refusedTargets')]
    public function testNonPublicTargetsAreRefusedBeforeAnyConnection(string $target): void
    {
        $start = hrtime(true);

        try {
            (new StreamSmtpConnector(new PublicNetworkGuard()))->connect($target, $this->port, 5.0);
            self::fail('The target was dialled.');
        } catch (SmtpFailure $failure) {
            self::assertStringContainsString('not a public address', $failure->getMessage());
        }

        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9, 'A refusal must not wait for a connection.');
        self::assertFalse(@stream_socket_accept($this->listener, 0), 'The listener saw a connection.');
    }
}
