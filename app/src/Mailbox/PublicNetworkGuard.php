<?php

namespace App\Mailbox;

/**
 * Decides whether an IP address is a public unicast address that the SMTP probe may dial.
 *
 * Policy: deny first, then allow only global unicast. Every doubt is a refusal: text that is not a canonical
 * IP literal (short forms, decimal or hex numbers, brackets, zone ids, blanks) is never interpreted.
 * IPv4-mapped, NAT64, 6to4 and Teredo addresses are refused outright; an MX record never needs them.
 * The deny list is kept here (not taken from a library) so that a library update cannot widen it silently.
 */
final class PublicNetworkGuard
{
    /** Blocks that never receive a probe (IANA IPv4 and IPv6 special-purpose address registries, RFC 6890 and its updates, plus multicast and reserved space). */
    private const DENIED = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '::/96', '::ffff:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64',
        '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20', '5f00::/16', 'fc00::/7', 'fe80::/10',
        'fec0::/10', 'ff00::/8',
    ];

    /** The only IPv6 space that holds public hosts (IANA global unicast); everything else is refused. */
    private const IPV6_GLOBAL_UNICAST = '2000::/3';

    /**
     * Validates an address and returns the form to dial.
     *
     * @param string $ip candidate from a DNS answer or other untrusted input
     *
     * @return string|null canonical text form (lower case, compressed IPv6) when public; null when refused or unparsable
     */
    public function canonicalPublic(string $ip): ?string
    {
        $literal = filter_var($ip, FILTER_VALIDATE_IP);
        $packed = false === $literal ? false : inet_pton($literal);
        if (false === $packed) {
            return null;
        }
        if (16 === strlen($packed) && !self::inBlock($packed, self::IPV6_GLOBAL_UNICAST)) {
            return null;
        }
        foreach (self::DENIED as $block) {
            if (self::inBlock($packed, $block)) {
                return null;
            }
        }

        return inet_ntop($packed) ?: null;
    }

    /** True when {@see canonicalPublic()} accepts the address. */
    public function allows(string $ip): bool
    {
        return null !== $this->canonicalPublic($ip);
    }

    /** Compares the network prefix byte-wise; an IPv4 address never matches an IPv6 block and the other way round. */
    private static function inBlock(string $packed, string $cidr): bool
    {
        [$network, $prefix] = explode('/', $cidr);
        $base = (string) inet_pton($network);
        if (strlen($base) !== strlen($packed)) {
            return false;
        }
        $wholeBytes = intdiv((int) $prefix, 8);
        if (substr($packed, 0, $wholeBytes) !== substr($base, 0, $wholeBytes)) {
            return false;
        }
        $restBits = (int) $prefix % 8;
        if (0 === $restBits) {
            return true;
        }
        $mask = (0xFF << (8 - $restBits)) & 0xFF;

        return (ord($packed[$wholeBytes]) & $mask) === (ord($base[$wholeBytes]) & $mask);
    }
}
