<?php

namespace App\Tests\Mailbox;

use App\Mailbox\PublicNetworkGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\IpUtils;

/** PAR-MAIL-04: the probe never dials a private, loopback, link-local, reserved or transition-mechanism address. */
final class PublicNetworkGuardTest extends TestCase
{
    /** The deny list of the IANA special-purpose registries, typed again here on purpose so a change of the class shows up as a failing test. */
    private const DENIED_BLOCKS = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64',
        '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20', '5f00::/16', 'fc00::/7', 'fe80::/10',
        'fec0::/10', 'ff00::/8',
    ];

    /** @return array{string, string} first and last address of a CIDR block */
    private static function bounds(string $cidr): array
    {
        [$base, $prefix] = explode('/', $cidr);
        $packed = (string) inet_pton($base);
        $first = $last = '';
        for ($i = 0; $i < strlen($packed); ++$i) {
            $fixed = max(0, min(8, (int) $prefix - $i * 8));
            $mask = (0xFF << (8 - $fixed)) & 0xFF;
            $first .= chr(ord($packed[$i]) & $mask);
            $last .= chr((ord($packed[$i]) & $mask) | (~$mask & 0xFF));
        }

        return [(string) inet_ntop($first), (string) inet_ntop($last)];
    }

    /** @return iterable<string, array{string}> */
    public static function blockEnds(): iterable
    {
        foreach (self::DENIED_BLOCKS as $cidr) {
            [$first, $last] = self::bounds($cidr);
            yield $cidr.' first '.$first => [$first];
            yield $cidr.' last '.$last => [$last];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function symfonyPrivateSubnetEnds(): iterable
    {
        foreach (IpUtils::PRIVATE_SUBNETS as $cidr) {
            [$first, $last] = self::bounds($cidr);
            yield $cidr.' first '.$first => [$first];
            yield $cidr.' last '.$last => [$last];
        }
    }

    #[DataProvider('blockEnds')]
    public function testFirstAndLastAddressOfEveryDeniedBlockAreRefused(string $ip): void
    {
        self::assertNull((new PublicNetworkGuard())->canonicalPublic($ip));
        self::assertFalse((new PublicNetworkGuard())->allows($ip));
    }

    /** Symfony adds entries to its list with security releases; the guard must keep covering all of them. */
    #[DataProvider('symfonyPrivateSubnetEnds')]
    public function testEverySymfonyPrivateSubnetIsCovered(string $ip): void
    {
        self::assertFalse((new PublicNetworkGuard())->allows($ip));
    }

    /** @return iterable<string, array{string}> */
    public static function neighboursOutsideTheBlocks(): iterable
    {
        $addresses = [
            '1.0.0.0', '9.255.255.255', '11.0.0.0', '100.63.255.255', '100.128.0.0', '126.255.255.255', '128.0.0.0',
            '169.253.255.255', '169.255.0.0', '172.15.255.255', '172.32.0.0', '191.255.255.255', '192.0.1.0',
            '192.0.1.255', '192.0.3.0', '192.88.98.255', '192.88.100.0', '192.167.255.255', '192.169.0.0',
            '198.17.255.255', '198.20.0.0', '198.51.99.255', '198.51.101.0', '203.0.112.255', '203.0.114.0',
            '223.255.255.255', '8.8.8.8', '1.1.1.1', '93.184.216.34',
            '2000::1', '2001:200::', '2001:4860:4860::8888', '2001:db7:ffff:ffff:ffff:ffff:ffff:ffff',
            '2001:db9::', '2003::', '2a00:1450:4001:81b::200e', '3ffe:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
            '3fff:1000::', '3fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
        ];
        foreach ($addresses as $ip) {
            yield $ip => [$ip];
        }
    }

    #[DataProvider('neighboursOutsideTheBlocks')]
    public function testPublicNeighboursOfTheBlocksAreAllowed(string $ip): void
    {
        self::assertSame($ip, (new PublicNetworkGuard())->canonicalPublic($ip));
    }

    public function testIpv6OutsideGlobalUnicastIsRefused(): void
    {
        $guard = new PublicNetworkGuard();
        foreach (['1fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', '4000::', '8000::1', 'a000::1', 'e000::1'] as $ip) {
            self::assertFalse($guard->allows($ip), $ip);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unparsableOrAmbiguousForms(): iterable
    {
        $forms = [
            'empty' => '', 'blank' => ' ', 'word' => 'localhost', 'host' => 'mx.example.net',
            'short ipv4' => '127.1', 'decimal ipv4' => '2130706433', 'hex ipv4' => '0x7f.0.0.1',
            'octal ipv4' => '0177.0.0.1', 'leading zero' => '08.8.8.8', 'three octets' => '1.2.3',
            'five octets' => '1.2.3.4.5', 'octet over 255' => '256.1.1.1', 'full-width digits' => '１２７.０.０.１',
            'brackets' => '[::1]', 'bracketed public' => '[2001:4860:4860::8888]', 'zone id' => 'fe80::1%eth0',
            'public with zone id' => '2001:4860:4860::8888%eth0', 'trailing blank' => '8.8.8.8 ',
            'leading blank' => ' 8.8.8.8', 'trailing newline' => "8.8.8.8\n", 'trailing nul' => "8.8.8.8\0",
            'port suffix' => '8.8.8.8:25', 'cidr suffix' => '8.8.8.8/32', 'ipv6 with too many groups' => '1:2:3:4:5:6:7:8:9',
        ];
        foreach ($forms as $name => $form) {
            yield $name => [$form];
        }
    }

    #[DataProvider('unparsableOrAmbiguousForms')]
    public function testAnythingThatIsNotACanonicalLiteralFailsClosed(string $form): void
    {
        self::assertNull((new PublicNetworkGuard())->canonicalPublic($form));
    }

    /** @return iterable<string, array{string}> */
    public static function transitionForms(): iterable
    {
        $forms = [
            'mapped loopback' => '::ffff:127.0.0.1', 'mapped loopback hex' => '::ffff:7f00:1',
            'mapped public' => '::ffff:8.8.8.8', 'mapped public hex' => '::ffff:808:808',
            'compatible loopback' => '::7f00:1', 'compatible public' => '::808:808',
            'nat64 loopback' => '64:ff9b::7f00:1', 'nat64 public' => '64:ff9b::808:808', 'nat64 local use' => '64:ff9b:1::1',
            '6to4 loopback' => '2002:7f00:1::', '6to4 public' => '2002:808:808::1',
            'teredo' => '2001:0:4136:e378:8000:63bf:3fff:fdd2', 'teredo upper case' => '2001:0:4136:E378:8000:63BF:3FFF:FDD2',
        ];
        foreach ($forms as $name => $form) {
            yield $name => [$form];
        }
    }

    /** MX records never legitimately point to a transition address, so the embedded IPv4 address is not decoded. */
    #[DataProvider('transitionForms')]
    public function testTransitionAddressesAreRefusedOutright(string $form): void
    {
        self::assertFalse((new PublicNetworkGuard())->allows($form));
    }

    public function testReturnsTheCanonicalFormForDialing(): void
    {
        $guard = new PublicNetworkGuard();

        self::assertSame('2a00:1450:4001:81b::200e', $guard->canonicalPublic('2A00:1450:4001:081B:0000:0000:0000:200E'));
        self::assertSame('2001:4860:4860::8888', $guard->canonicalPublic('2001:4860:4860:0:0:0:0:8888'));
        self::assertSame('93.184.216.34', $guard->canonicalPublic('93.184.216.34'));
    }
}
