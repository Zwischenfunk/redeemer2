<?php

namespace App\Mailbox;

use NetDNS2\Exception as DnsException;
use NetDNS2\Resolver;
use NetDNS2\RR\A;
use NetDNS2\RR\AAAA;
use NetDNS2\RR\MX;

/**
 * DNS lookups with a time limit, through the library NetDNS2 (`mikepultz/netdns2`). `dns_get_record()` has no time
 * limit: it waits as long as the system resolver configuration says, which the application does not control.
 *
 * The answers have the shape of `dns_get_record()`, so that {@see DnsMxResolver} does not depend on the library.
 * The library has a time limit per socket operation only, not per lookup. A lookup asks each name server in turn and
 * waits at most {@see WAITS_PER_SERVER} times per server, so this class divides the time limit of the call by that
 * number and by the number of servers. Thus the call ends within its time limit.
 *
 * Limit of this bound: after a truncated UDP answer, the library reads the TCP answer without a time limit once the
 * first bytes have come. Only the configured resolvers (the operator's own servers) can cause this, not a remote zone.
 */
final class NetDnsLookup
{
    /** Waits per server: UDP send and receive, then TCP connect, send and receive after a truncated answer. */
    private const WAITS_PER_SERVER = 5;

    /** The system resolver configuration; it names the name servers when the caller names none. */
    private const RESOLV_CONF = '/etc/resolv.conf';

    /** @var list<string>|null */
    private ?array $nameservers;

    /**
     * @param list<string>|null $nameservers IP addresses of the resolvers; null reads them from `/etc/resolv.conf` on first use
     * @param int $port UDP and TCP port of the resolvers; tests use a port on 127.0.0.1
     */
    public function __construct(?array $nameservers = null, private readonly int $port = 53)
    {
        $this->nameservers = $nameservers;
    }

    /**
     * @param string $name absolute name (trailing dot)
     * @param int $type `DNS_MX`, or `DNS_A | DNS_AAAA` for both address families
     * @param float $seconds the call returns within this time
     *
     * @return list<array<string, mixed>>|false the records; false when no lookup gave an answer
     */
    public function __invoke(string $name, int $type, float $seconds): array|false
    {
        $kinds = match ($type) {
            DNS_MX => ['MX'],
            DNS_A | DNS_AAAA => ['A', 'AAAA'],
            default => throw new \LogicException('Only MX and address lookups are supported.'),
        };
        $nameservers = $this->nameservers();
        if ([] === $nameservers) {
            return false;
        }

        $deadlineNs = Nanoseconds::now() + Nanoseconds::fromSeconds($seconds);
        $records = [];
        $answered = false;
        foreach ($kinds as $index => $kind) {
            $remainingNs = $deadlineNs - Nanoseconds::now();
            if ($remainingNs <= 0) {
                break;
            }
            // The kinds that are still to come share the time that is left.
            $waitSeconds = Nanoseconds::toSeconds($remainingNs) / max(1, count($kinds) - $index) / (self::WAITS_PER_SERVER * count($nameservers));
            $resolver = new Resolver(['nameservers' => $nameservers, 'dns_port' => $this->port, 'timeout' => $waitSeconds]);
            try {
                $answer = $resolver->query($name, $kind)->answer;
            } catch (DnsException) {
                continue; // no answer from any server, or an error code such as NXDOMAIN
            }
            $answered = true;
            foreach ($answer as $record) {
                $row = self::row($record);
                if (null !== $row) {
                    $records[] = $row;
                }
            }
        }

        return $answered ? $records : false;
    }

    /** @return array<string, mixed>|null the record as `dns_get_record()` gives it; null for other types and unusable names */
    private static function row(object $record): ?array
    {
        return match (true) {
            $record instanceof MX => self::mxRow($record),
            $record instanceof A => self::addressRow('A', 'ip', (string) $record->address),
            $record instanceof AAAA => self::addressRow('AAAA', 'ipv6', (string) $record->address),
            default => null,
        };
    }

    /**
     * The library writes IPv6 addresses in full; `dns_get_record()` compresses them.
     *
     * @return array<string, string>|null
     */
    private static function addressRow(string $type, string $field, string $literal): ?array
    {
        $packed = @inet_pton($literal);
        $text = false === $packed ? false : inet_ntop($packed);

        return false === $text ? null : ['type' => $type, $field => $text];
    }

    /** @return array{type: string, pri: int, target: string}|null */
    private static function mxRow(MX $record): ?array
    {
        // The library shows Punycode names in Unicode when intl is loaded; the probe needs the ASCII form back.
        $target = (string) $record->exchange;
        if (1 !== preg_match('/\A[\x21-\x7e]*\z/', $target)) {
            $target = idn_to_ascii($target, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (false === $target) {
                return null;
            }
        }

        return ['type' => 'MX', 'pri' => (int) $record->preference, 'target' => $target];
    }

    /** @return list<string> */
    private function nameservers(): array
    {
        if (null === $this->nameservers) {
            try {
                $reader = new Resolver();
                $reader->setServers(self::RESOLV_CONF);
                $this->nameservers = array_values(array_filter($reader->nameservers, 'is_string'));
            } catch (DnsException) {
                $this->nameservers = []; // no readable configuration: every lookup fails, as with dns_get_record()
            }
        }

        return $this->nameservers;
    }
}
