<?php

namespace App\Mailbox;

/**
 * Finds the mail hosts of a domain from DNS and keeps only addresses the probe may dial.
 *
 * All lookups ask for absolute names (trailing dot), so the search domains of the server's resolver never apply.
 * The resolvers of the server are the only thing that leaves the application here; the probe itself dials the IP literals
 * returned from this class and never a host name, so a second resolution cannot point it somewhere else.
 *
 * Every lookup has a time limit: at most {@see QUERY_SECONDS}, and never more than is left until the deadline of the caller.
 * When the deadline comes, no further lookup starts, and the hosts found so far are the result.
 */
final class DnsMxResolver implements MxResolver
{
    /** Labels of 1 to 63 letters, digits, underscores and inner hyphens; 253 octets at most. */
    private const HOST_NAME = '/\A(?=.{1,253}\z)(?:[A-Za-z0-9_](?:[A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?\.)*[A-Za-z0-9_](?:[A-Za-z0-9_-]{0,61}[A-Za-z0-9_])?\z/';

    /** Longest time for one lookup (MX, or A and AAAA of one host). */
    public const QUERY_SECONDS = 5.0;

    private readonly \Closure $lookup;

    private readonly \Closure $monotonicNs;

    /**
     * @param \Closure(string, int, float): (list<array<string, mixed>>|false)|null $lookup name, `DNS_MX` or `DNS_A | DNS_AAAA`,
     *                                                                                   time limit in seconds; answers shaped like `dns_get_record()`; tests replace it
     * @param \Closure(): int|null $monotonicNs monotonic clock in nanoseconds; tests replace it
     */
    public function __construct(
        private readonly PublicNetworkGuard $guard,
        ?\Closure $lookup = null,
        ?\Closure $monotonicNs = null,
    ) {
        $this->lookup = $lookup ?? (new NetDnsLookup())(...);
        $this->monotonicNs = $monotonicNs ?? Nanoseconds::now(...);
    }

    public function resolve(string $domain, int $deadlineNs): MailRoutes
    {
        $mxRecords = $this->records($domain, DNS_MX, $deadlineNs);
        if (null === $mxRecords) {
            return self::outOfTime();
        }
        $nullMx = false;
        $targets = [];
        foreach ($mxRecords as $record) {
            $target = $record['target'] ?? null;
            $preference = $record['pri'] ?? null;
            if (!is_string($target) || !is_int($preference)) {
                continue;
            }
            $target = strtolower(rtrim($target, '.'));
            if ('' === $target) {
                $nullMx = true; // RFC 7505: the domain says it takes no mail
            } elseif (1 === preg_match(self::HOST_NAME, $target)) {
                $targets[] = [$preference, $target];
            }
        }

        $implicit = [] === $mxRecords;
        if ($implicit) {
            $targets = [[0, $domain]]; // RFC 5321 section 5.1: without MX records the domain itself is the mail host
        } elseif ([] === $targets) {
            return $nullMx
                ? MailRoutes::noMailHost('The domain does not accept mail (null MX)')
                : MailRoutes::noDialableAddress('The MX records name no usable mail host');
        }
        usort($targets, static fn (array $a, array $b): int => $a[0] <=> $b[0]); // preference order; equal preferences keep DNS order

        $hosts = [];
        $refused = 0;
        $outOfTime = false;
        foreach (array_slice($targets, 0, MailRoutes::MAX_HOSTS) as [, $name]) {
            $addresses = $this->records($name, DNS_A | DNS_AAAA, $deadlineNs);
            if (null === $addresses) {
                $outOfTime = true;
                break;
            }
            $ipv4 = [];
            $ipv6 = [];
            foreach ($addresses as $record) {
                $literal = $record['ip'] ?? $record['ipv6'] ?? null;
                $ip = is_string($literal) ? $this->guard->canonicalPublic($literal) : null;
                if (null === $ip) {
                    ++$refused;
                } elseif (str_contains($ip, ':')) {
                    $ipv6[] = $ip;
                } else {
                    $ipv4[] = $ip;
                }
            }
            $ips = array_slice(array_values(array_unique([...$ipv4, ...$ipv6])), 0, MailRoutes::MAX_ADDRESSES_PER_HOST);
            if ([] !== $ips) {
                $hosts[] = new MailHost($name, $ips);
            }
        }

        if ([] !== $hosts) {
            return MailRoutes::to($hosts);
        }
        if ($outOfTime) {
            return self::outOfTime();
        }
        if ($refused > 0) {
            return MailRoutes::noDialableAddress('The mail hosts resolve to non-public addresses only');
        }

        return $implicit
            ? MailRoutes::noMailHost('MX records not found or an error occurred')
            : MailRoutes::noDialableAddress('The mail hosts could not be resolved');
    }

    /** @return list<array<string, mixed>>|null the records (empty when the lookup failed); null when no time is left for the lookup */
    private function records(string $name, int $type, int $deadlineNs): ?array
    {
        $remainingNs = $deadlineNs - ($this->monotonicNs)();
        if ($remainingNs <= 0) {
            return null;
        }
        $records = ($this->lookup)($name.'.', $type, min(self::QUERY_SECONDS, Nanoseconds::toSeconds($remainingNs)));

        return false === $records ? [] : array_values(array_filter($records, 'is_array'));
    }

    private static function outOfTime(): MailRoutes
    {
        return MailRoutes::noMailHost('The DNS lookups took too long');
    }
}
