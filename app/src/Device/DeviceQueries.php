<?php

namespace App\Device;

use Doctrine\DBAL\Connection;

/** What the device overview and the device forms show. */
final readonly class DeviceQueries
{
    /** "online" as on the node list: seen within four hours, midnight placeholders excluded. */
    private const ONLINE = "coalesce(%1\$s.last_seen >= now() - interval '4 hours' AND to_char(%1\$s.last_seen, 'HH24MISS') <> '000000', false) AS online";

    public function __construct(private Connection $db)
    {
    }

    /**
     * The devices of a node with their IPv4 address, main devices first. As in legacy, a device without IPv4 is not listed.
     *
     * @return list<array<string, mixed>>
     */
    public function devices(int $nodeId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT d.*, s.ip, s.usage, '.sprintf(self::ONLINE, 'd').'
               FROM devices d JOIN ips s ON s.id_devices = d.id
              WHERE d.id_nodes = ? ORDER BY s.usage, lower(d.name), d.id',
            [$nodeId],
        );
    }

    /**
     * The IPv6 addresses of a node: those on the node, then those on its devices. v642_pair marks the derived pair;
     * movable marks an address that may move to another node (DeviceRules::movable).
     *
     * @return list<array<string, mixed>>
     */
    public function addresses(int $nodeId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT i.*, d.name AS device, coalesce(i.name, d.name) AS label, coalesce(s.usage, \'main\') AS usage,
                    '.DeviceAccess::V642_PAIR.' AS v642_pair, '.sprintf(self::ONLINE, 'i').'
               FROM ip6 i LEFT JOIN devices d ON d.id = i.id_devices LEFT JOIN ips s ON s.id_devices = d.id
              WHERE i.id_nodes = :node OR d.id_nodes = :node
              ORDER BY usage, lower(coalesce(i.name, d.name)), i.id',
            ['node' => $nodeId],
        );

        // Adds whether the move link shows: only an address that may leave its node.
        return array_map(static fn (array $row): array => $row + ['movable' => DeviceRules::movable((string) $row['ip6'])], $rows);
    }

    /**
     * The real nodes that a member manages, as targets of a move.
     *
     * @return array<int, string> names by id
     */
    public function managedNodes(int $memberId): array
    {
        $rows = $this->db->fetchAllKeyValue(
            'SELECT id, name FROM nodes WHERE id > 0 AND :member IN (id_members, id_tech_c) ORDER BY lower(name), id',
            ['member' => $memberId],
        );

        return self::byId($rows);
    }

    /**
     * The main devices of a node, as assignments of an IPv6 address.
     *
     * @return array<int, string> names by id
     */
    public function mainDevices(int $nodeId): array
    {
        $rows = $this->db->fetchAllKeyValue(
            "SELECT d.id, d.name FROM devices d LEFT JOIN ips s ON s.id_devices = d.id
              WHERE d.id_nodes = ? AND s.usage IS DISTINCT FROM 'v642' ORDER BY lower(d.name), d.id",
            [$nodeId],
        );

        return self::byId($rows);
    }

    /**
     * Up to five random free addresses of the v642 pool, as in the legacy form.
     *
     * @return array<int, string> addresses by ips id
     */
    public function freeV642(): array
    {
        $rows = $this->db->fetchAllKeyValue(
            "SELECT id, ip FROM ips WHERE usage = 'v642' AND id_nodes IS NULL AND id_devices IS NULL AND id_members IS NULL ORDER BY random() LIMIT 5",
        );

        return self::byId($rows);
    }

    /**
     * The DNS flags of a v642 device as the legacy form reads them: from its first address, AAAA records first.
     *
     * @return array{dns_forward: bool, dns_reverse: bool}
     */
    public function v642Flags(int $deviceId): array
    {
        $row = $this->db->fetchAssociative('SELECT dns_forward, dns_reverse FROM ip6 WHERE id_devices = ? ORDER BY dns_forward DESC, id LIMIT 1', [$deviceId]);

        return ['dns_forward' => (bool) ($row['dns_forward'] ?? true), 'dns_reverse' => (bool) ($row['dns_reverse'] ?? true)];
    }

    /**
     * @param array<mixed, mixed> $rows values by id, as fetchAllKeyValue gives them
     *
     * @return array<int, string>
     */
    private static function byId(array $rows): array
    {
        return array_map(strval(...), array_combine(array_map(intval(...), array_keys($rows)), $rows));
    }
}
