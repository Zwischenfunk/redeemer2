<?php

namespace App\Tests\Mailbox;

use App\Mailbox\Nanoseconds;
use App\Mailbox\NetDnsLookup;
use PHPUnit\Framework\TestCase;

/**
 * PAR-MAIL-04: the DNS adapter with the real library, against DNS servers on 127.0.0.1 only.
 * The answering server is a child process (`Support/loopback-dns-server.php`) that never forwards a question.
 */
final class NetDnsLookupTest extends TestCase
{
    /** @var list<resource> */
    private array $processes = [];

    /** @var list<resource> */
    private array $sockets = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        foreach ($this->sockets as $socket) {
            fclose($socket);
        }
    }

    /**
     * Starts a loopback DNS server for the zone and returns its port.
     *
     * @param array<string, mixed> $zone
     */
    private function server(array $zone): int
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/Support/loopback-dns-server.php', json_encode($zone, JSON_THROW_ON_ERROR)],
            [1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
        );
        self::assertIsResource($process);
        $this->processes[] = $process;
        $port = (int) fgets($pipes[1]);
        self::assertGreaterThan(0, $port, 'The loopback DNS server did not start.');

        return $port;
    }

    /** A UDP port on 127.0.0.1 that takes questions and never answers. */
    private function silentServer(): int
    {
        $socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
        self::assertNotFalse($socket, (string) $error);
        $this->sockets[] = $socket;

        return (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    }

    /** @return array{0: list<array<string, mixed>>|false, 1: float} the answer and the seconds the lookup took */
    private static function timed(NetDnsLookup $lookup, string $name, int $type, float $seconds): array
    {
        $start = Nanoseconds::now();
        $records = $lookup($name, $type, $seconds);

        return [$records, Nanoseconds::toSeconds(Nanoseconds::now() - $start)];
    }

    public function testMxAnswersHaveTheShapeOfDnsGetRecord(): void
    {
        $port = $this->server(['MX example.net.' => [[20, 'mx2.example.net'], [10, 'mx1.example.net']]]);

        $records = (new NetDnsLookup(['127.0.0.1'], $port))('example.net.', DNS_MX, 2.0);

        self::assertSame([
            ['type' => 'MX', 'pri' => 20, 'target' => 'mx2.example.net'],
            ['type' => 'MX', 'pri' => 10, 'target' => 'mx1.example.net'],
        ], $records);
    }

    public function testAddressLookupAsksForIpv4AndIpv6(): void
    {
        $port = $this->server([
            'A mx1.example.net.' => ['8.8.8.10'],
            'AAAA mx1.example.net.' => ['2001:4860:4860::8888'],
        ]);

        $records = (new NetDnsLookup(['127.0.0.1'], $port))('mx1.example.net.', DNS_A | DNS_AAAA, 2.0);

        self::assertSame([['type' => 'A', 'ip' => '8.8.8.10'], ['type' => 'AAAA', 'ipv6' => '2001:4860:4860::8888']], $records);
    }

    public function testOneMissingAddressFamilyKeepsTheOther(): void
    {
        $port = $this->server(['AAAA mx1.example.net.' => ['2001:4860:4860::8888']]);

        $records = (new NetDnsLookup(['127.0.0.1'], $port))('mx1.example.net.', DNS_A | DNS_AAAA, 2.0);

        self::assertSame([['type' => 'AAAA', 'ipv6' => '2001:4860:4860::8888']], $records);
    }

    public function testUnknownNameFails(): void
    {
        $port = $this->server([]);

        self::assertFalse((new NetDnsLookup(['127.0.0.1'], $port))('nxdomain.invalid.', DNS_MX, 2.0));
    }

    public function testSilentServerFailsWithinTheTimeLimit(): void
    {
        $port = $this->silentServer();

        [$records, $seconds] = self::timed(new NetDnsLookup(['127.0.0.1', '127.0.0.1'], $port), 'example.net.', DNS_A | DNS_AAAA, 0.5);

        self::assertFalse($records);
        self::assertLessThan(0.75, $seconds);
        self::assertGreaterThan(0.05, $seconds, 'The lookup waited for an answer.');
    }

    public function testTruncatedAnswerFailsWithinTheTimeLimit(): void
    {
        $port = $this->server(['truncate' => true]);

        [$records, $seconds] = self::timed(new NetDnsLookup(['127.0.0.1'], $port), 'example.net.', DNS_MX, 0.5);

        self::assertFalse($records);
        self::assertLessThan(0.75, $seconds);
    }

    public function testNoTimeMeansNoQuestion(): void
    {
        $port = $this->silentServer();

        [$records, $seconds] = self::timed(new NetDnsLookup(['127.0.0.1'], $port), 'example.net.', DNS_MX, 0.0);

        self::assertFalse($records);
        self::assertLessThan(0.05, $seconds);
    }
}
