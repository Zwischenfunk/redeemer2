<?php

namespace App\Device;

/**
 * An IPv6 address. It hangs on a node (id_nodes) or on a device (id_devices); nodeId is the node in both cases.
 * The two addresses that insertv642 derives from the IPv4 address of a v642 device belong to that device (v642Pair).
 */
final readonly class Address
{
    public function __construct(
        public int $id,
        public string $ip6,
        public int $nodeId,
        public ?int $deviceId,
        public ?string $name,
        public ?string $antenna,
        public ?string $hardware,
        public ?string $ssid,
        public ?string $mac,
        public bool $smokeping,
        public bool $dnsForward,
        public bool $dnsReverse,
        public bool $nodemaster,
        public bool $v642Pair,
    ) {
    }

    /** @param array<string, mixed> $row a row of the table ip6 with node_id (the node, also through the device) and v642_pair */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'], (string) $row['ip6'], (int) $row['node_id'], null === $row['id_devices'] ? null : (int) $row['id_devices'],
            self::optional($row['name']), self::optional($row['antenna']), self::optional($row['hardware']), self::optional($row['ssid']), self::optional($row['mac']),
            (bool) $row['smokeping'], (bool) $row['dns_forward'], (bool) $row['dns_reverse'], (bool) $row['nodemaster'], (bool) $row['v642_pair'],
        );
    }

    /** The value of the assignment field: "n-<node>" or "d-<device>". */
    public function assignment(): string
    {
        return null === $this->deviceId ? 'n-'.$this->nodeId : 'd-'.$this->deviceId;
    }

    private static function optional(mixed $value): ?string
    {
        return null === $value ? null : (string) $value;
    }
}
