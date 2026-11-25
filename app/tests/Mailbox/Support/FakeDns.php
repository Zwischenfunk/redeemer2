<?php

namespace App\Tests\Mailbox\Support;

/**
 * A DNS zone in memory with the shape of `dns_get_record()`: it answers from a map and writes down every question.
 * A name or type that is not in the map fails the way the system resolver does when it gets no answer: with `false`.
 */
final class FakeDns
{
    /** @var list<string> "MX name." or "ADDR name." of every lookup, in order */
    public array $queries = [];

    /** @param array<string, list<array<string, mixed>>> $zone "MX name." or "ADDR name." => records */
    public function __construct(private readonly array $zone)
    {
    }

    /** @return list<array<string, mixed>>|false */
    public function __invoke(string $name, int $type): array|false
    {
        $kind = match ($type) {
            DNS_MX => 'MX',
            DNS_A | DNS_AAAA => 'ADDR',
            default => throw new \LogicException('The resolver may only ask for MX and address records.'),
        };
        $key = $kind.' '.$name;
        $this->queries[] = $key;

        return $this->zone[$key] ?? false;
    }

    /** @return array<string, mixed> */
    public static function mx(int $preference, string $target): array
    {
        return ['host' => 'example.net', 'class' => 'IN', 'ttl' => 300, 'type' => 'MX', 'pri' => $preference, 'target' => $target];
    }

    /** @return array<string, mixed> */
    public static function a(string $ip): array
    {
        return ['host' => 'mx.example.net', 'class' => 'IN', 'ttl' => 300, 'type' => 'A', 'ip' => $ip];
    }

    /** @return array<string, mixed> */
    public static function aaaa(string $ip): array
    {
        return ['host' => 'mx.example.net', 'class' => 'IN', 'ttl' => 300, 'type' => 'AAAA', 'ipv6' => $ip];
    }
}
