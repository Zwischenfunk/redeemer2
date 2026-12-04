<?php

namespace App\Device;

/** A device of a node with its IPv4 address. A v642 device has an address from the v642 pool; all others are main devices. */
final readonly class Device
{
    public function __construct(
        public int $id,
        public int $nodeId,
        public string $name,
        public ?string $antenna,
        public ?string $hardware,
        public ?string $ssid,
        public ?string $mac,
        public bool $smokeping,
        public bool $nodemaster,
        public ?int $ipsId,
        public ?string $ip,
        public ?string $usage,
    ) {
    }

    /** @param array<string, mixed> $row a row of the table devices with ips_id, ip and usage of its ips row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'], (int) $row['id_nodes'], (string) $row['name'],
            self::optional($row['antenna']), self::optional($row['hardware']), self::optional($row['ssid']), self::optional($row['mac']),
            (bool) $row['smokeping'], (bool) $row['nodemaster'],
            null === $row['ips_id'] ? null : (int) $row['ips_id'], self::optional($row['ip']), self::optional($row['usage']),
        );
    }

    public function isV642(): bool
    {
        return 'v642' === $this->usage;
    }

    /** A nullable column as text. */
    public static function optional(mixed $value): ?string
    {
        return null === $value ? null : (string) $value;
    }
}
