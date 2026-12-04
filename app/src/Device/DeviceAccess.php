<?php

namespace App\Device;

use App\Member\Actor;
use App\Member\Denied;
use App\Member\NotFound;
use App\Node\Node;
use App\Node\NodeAccess;
use App\Node\Rejected;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;

/**
 * The way to a device or an IPv6 address through the rights on its node (NodeAccess).
 *
 * Writes: open a transaction and call with lock: true. The node row is locked first, then the device or address row.
 * The row is read again after the node lock; if it is not on that node any more, the write stops with Rejected.
 * Moves lock the source and the target node in ascending id order (nodes()) and then the row (deviceOn(), addressOn()
 * with the source). A row that left the source in the meantime stops the move with Rejected, so a move locks no other
 * node and two moves cannot deadlock.
 */
final readonly class DeviceAccess
{
    /** An address of the pair that insertv642 derives from the IPv4 address of the bound v642 device. */
    public const V642_PAIR = <<<'SQL'
        EXISTS (SELECT 1 FROM ips v
                 WHERE v.id_devices = i.id_devices AND v.usage = 'v642'
                   AND abbrev(i.ip6::inet) IN (abbrev(('2a02:61:0:ee:0:ffff:' || ip4_to_hex(v.ip::inet))::inet),
                                               abbrev(('2a02:61:0:ee:1:ffff:' || ip4_to_hex(v.ip::inet))::inet)))
        SQL;

    private const DEVICE = 'SELECT d.*, s.id AS ips_id, s.ip, s.usage FROM devices d LEFT JOIN ips s ON s.id_devices = d.id WHERE d.id = ?';

    public function __construct(private Connection $db, private NodeAccess $nodes)
    {
    }

    /**
     * A device of the given kind on a node that the actor manages. A device of the other kind is not found.
     *
     * @return array{Device, Node}
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected if the device moved to another node before the lock
     */
    public function device(Actor $actor, int $id, bool $v642, bool $lock = false): array
    {
        $node = $this->nodes->managed($actor, $this->nodeOf('SELECT id_nodes FROM devices WHERE id = ?', $id), $lock);

        return [$this->deviceOn($id, $v642, $node->id, $lock), $node];
    }

    /**
     * An IPv6 address on a node that the actor manages, also through its device.
     *
     * @return array{Address, Node}
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected if the address moved to another node before the lock
     */
    public function address(Actor $actor, int $id, bool $lock = false): array
    {
        $sql = 'SELECT coalesce(i.id_nodes, d.id_nodes) FROM ip6 i LEFT JOIN devices d ON d.id = i.id_devices WHERE i.id = ?';
        $node = $this->nodes->managed($actor, $this->nodeOf($sql, $id), $lock);

        return [$this->addressOn($id, $node->id, $lock), $node];
    }

    /**
     * A device of the given kind on the given node, without a check of rights. For a write, lock the node first
     * (device(), nodes()) and then call this with lock: true.
     *
     * @throws NotFound
     * @throws Rejected if the device is not on that node (any more)
     */
    public function deviceOn(int $id, bool $v642, int $nodeId, bool $lock = false): Device
    {
        $device = $this->deviceRow($id, $lock);
        if (null === $device || $device->isV642() !== $v642) {
            throw new NotFound();
        }

        return $device->nodeId === $nodeId ? $device : throw self::changed();
    }

    /**
     * An IPv6 address on the given node, also through its device, without a check of rights. For a write, lock the
     * node first (address(), nodes()) and then call this with lock: true.
     *
     * @throws NotFound
     * @throws Rejected if the address is not on that node (any more)
     */
    public function addressOn(int $id, int $nodeId, bool $lock = false): Address
    {
        $row = $this->db->fetchAssociative(
            'SELECT i.*, coalesce(i.id_nodes, d.id_nodes) AS node_id, '.self::V642_PAIR.' AS v642_pair
               FROM ip6 i LEFT JOIN devices d ON d.id = i.id_devices WHERE i.id = ?'.($lock ? ' FOR UPDATE OF i' : ''),
            [$id],
        );
        if (false === $row || null === $row['node_id']) {
            throw new NotFound();
        }
        $address = Address::fromRow($row);

        return $address->nodeId === $nodeId ? $address : throw self::changed();
    }

    /**
     * A device without a check of rights, or NULL. In a write, call it only after the lock on the node of the device.
     */
    public function deviceRow(int $id, bool $lock = false): ?Device
    {
        $row = $this->db->fetchAssociative(self::DEVICE.($lock ? ' FOR UPDATE OF d' : ''), [$id]);

        return false === $row ? null : Device::fromRow($row);
    }

    /**
     * Locks the nodes in ascending id order and checks that the actor manages each of them.
     *
     * @return array<int, Node> by id
     *
     * @throws NotFound
     * @throws Denied
     */
    public function nodes(Actor $actor, int ...$ids): array
    {
        $ids = array_unique($ids);
        sort($ids);
        $nodes = [];
        foreach ($ids as $id) {
            $nodes[$id] = $this->nodes->managed($actor, $id, true);
        }

        return $nodes;
    }

    /**
     * Runs a write in one transaction. Known database errors become Rejected (DeviceRules::rejection); the transaction
     * is rolled back.
     *
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public function write(\Closure $write): mixed
    {
        try {
            return $this->db->transactional($write);
        } catch (DatabaseException $exception) {
            throw DeviceRules::rejection($exception) ?? $exception;
        }
    }

    /** @throws NotFound */
    private function nodeOf(string $sql, int $id): int
    {
        $nodeId = $this->db->fetchOne($sql, [$id]);

        return is_numeric($nodeId) ? (int) $nodeId : throw new NotFound();
    }

    private static function changed(): Rejected
    {
        return new Rejected('Der Eintrag wurde inzwischen verschoben. Bitte die Seite neu laden.');
    }
}
