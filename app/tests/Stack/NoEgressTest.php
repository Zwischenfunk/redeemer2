<?php

namespace App\Tests\Stack;

use App\Mailbox\NetDnsLookup;
use PHPUnit\Framework\TestCase;

/** The test network has no gateway: neither real MX hosts nor real DNS are reachable. */
final class NoEgressTest extends TestCase
{
    public function testPublicSmtpAndLdapPortsAreUnreachable(): void
    {
        foreach (['203.0.113.25:25', '203.0.113.25:587', '203.0.113.25:389'] as $target) {
            $socket = @stream_socket_client('tcp://'.$target, $errno, $error, 3);
            self::assertFalse($socket, $target.' must not be reachable');
        }
    }

    public function testPublicDnsDoesNotResolve(): void
    {
        self::assertFalse(@dns_get_record('gmail.com', DNS_MX));
        self::assertSame('no-such-host.example.net', gethostbyname('no-such-host.example.net'));
    }

    /** The mailbox probe asks the resolvers of /etc/resolv.conf itself; Docker's embedded DNS must not forward its questions either. */
    public function testMailboxDnsLookupGetsNoPublicAnswer(): void
    {
        $lookup = new NetDnsLookup();

        self::assertFalse($lookup('gmail.com.', DNS_MX, 2.0));
        self::assertFalse($lookup('gmail.com.', DNS_A | DNS_AAAA, 2.0));
    }

    public function testRealMailHostsAreNotConfigured(): void
    {
        self::assertSame('mail', parse_url((string) getenv('MAILER_DSN'), PHP_URL_HOST));
        self::assertSame('ldap', parse_url((string) getenv('LDAP_URI'), PHP_URL_HOST));
    }
}
