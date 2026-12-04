<?php

namespace App\Device;

use App\Member\Actor;
use App\Member\Denied;
use App\Member\NotFound;
use App\Node\Node;
use App\Node\NodeRules;
use App\Node\Rejected;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;

/**
 * Create, change, delete and move IPv6 addresses through the unchanged database routines.
 * An address hangs on a node ("n-<node>") or on a main device of that node ("d-<device>"). The pair of a v642 device
 * changes only through the v642 pages. The address of an entry does not change; to change it, delete the entry and
 * add a new one.
 */
final readonly class Addresses
{
    public function __construct(private Connection $db, private DeviceAccess $access)
    {
    }

    /**
     * insertip6 on the node or on a main device of the node.
     *
     * @param array<string, mixed> $input
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function create(Actor $actor, int $nodeId, array $input): void
    {
        // Locks the node, checks the rights and writes in one transaction.
        $this->write(function () use ($actor, $nodeId, $input): void {
            $this->access->nodes($actor, $nodeId);
            [$what, $thisId, $values] = $this->validated($nodeId, null, $input);
            $address = DeviceRules::ip6(DeviceRules::text($input, 'ip6') ?? '');
            $error = null === $address ? 'Keine gültige IPv6-Adresse.' : DeviceRules::rangeError($address, $nodeId);
            if (null !== $error || null === $address) {
                throw Rejected::fields(['ip6' => $error ?? '']);
            }
            $this->db->fetchOne('SELECT insertip6(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $what, $thisId, $address, $values['name'], Devices::flag($values['smokeping']),
                Devices::flag(NodeRules::checked($input['dns_forward'] ?? null)), Devices::flag(NodeRules::checked($input['dns_reverse'] ?? null)),
                $values['antenna'], $values['hardware'], $values['ssid'], $values['mac'],
            ]);
        });
    }

    /**
     * updateip6 with the stored address. The assignment may change to the node or another main device of the same node.
     *
     * @param array<string, mixed> $input
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function update(Actor $actor, int $id, array $input): void
    {
        // Locks the node, checks the rights and writes in one transaction.
        $this->write(function () use ($actor, $id, $input): void {
            [$address] = $this->editable($actor, $id, lock: true);
            $posted = DeviceRules::text($input, 'ip6');
            if (null !== $posted && DeviceRules::ip6($posted) !== DeviceRules::ip6($address->ip6)) {
                throw Rejected::fields(['ip6' => 'Die Adresse kann nicht geändert werden; bitte Eintrag löschen und neu anlegen.']);
            }
            [$what, $thisId, $values] = $this->validated($address->nodeId, $address, $input);
            $this->db->executeStatement('SELECT updateip6(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
                $id, 'n' === $what ? $thisId : null, 'd' === $what ? $thisId : null, $address->ip6, $values['name'], Devices::flag($values['smokeping']),
                Devices::flag(NodeRules::checked($input['dns_forward'] ?? null)), Devices::flag(NodeRules::checked($input['dns_reverse'] ?? null)),
                $values['antenna'], $values['hardware'], $values['ssid'], $values['mac'], Devices::flag(NodeRules::checked($input['nodemaster'] ?? null)),
            ]);
        });
    }

    /**
     * deleteip6.
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function delete(Actor $actor, int $id): Address
    {
        // Locks the node, checks the rights and writes in one transaction.
        return $this->write(function () use ($actor, $id): Address {
            [$address] = $this->editable($actor, $id, lock: true);
            $this->db->executeStatement('SELECT deleteip6(?)', [$id]);

            return $address;
        });
    }

    /**
     * Moves an address to another node of the actor; it hangs on that node afterwards and is no NodeMaster.
     * The address must be allowed on the target node (checkIp6Range mode 0), so a user block address stays.
     *
     * @param array<string, mixed> $input id_nodes: the target node
     *
     * @return array{Address, Node} the address before the move and the target node
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function move(Actor $actor, int $id, array $input): array
    {
        [$address] = $this->editable($actor, $id);
        $targetId = Devices::target($input, $address->nodeId);

        // Locks the node, checks the rights and writes in one transaction.
        return $this->write(function () use ($actor, $id, $address, $targetId): array {
            $nodes = $this->access->nodes($actor, $address->nodeId, $targetId);
            if ($this->access->addressOn($id, $address->nodeId, lock: true)->v642Pair) {
                throw new NotFound();
            }
            $error = DeviceRules::rangeError($address->ip6, $targetId);
            if (null !== $error) {
                throw Rejected::fields(['id_nodes' => $error]);
            }
            $this->db->executeStatement('UPDATE ip6 SET id_devices = NULL, nodemaster = false, id_nodes = ? WHERE id = ?', [$targetId, $id]);

            return [$address, $nodes[$targetId]];
        });
    }

    /**
     * An address that the IPv6 pages may change: not one of the derived pair of a v642 device.
     *
     * @return array{Address, Node}
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function editable(Actor $actor, int $id, bool $lock = false): array
    {
        $found = $this->access->address($actor, $id, $lock);

        return $found[0]->v642Pair ? throw new NotFound() : $found;
    }

    /**
     * The assignment and the fields. A device-bound address takes the device name, as the database trigger does later.
     *
     * @param array<string, mixed> $input
     *
     * @return array{string, int, array{name: string, antenna: string|null, hardware: string|null, ssid: string|null, mac: string|null, smokeping: bool}}
     *
     * @throws Rejected
     */
    private function validated(int $nodeId, ?Address $address, array $input): array
    {
        $assignment = is_string($input['ids'] ?? null) ? $input['ids'] : '';
        if ('n-'.$nodeId === $assignment) {
            return ['n', $nodeId, DeviceRules::device($input)];
        }
        $deviceId = 1 === preg_match('/^d-([1-9][0-9]{0,18})$/', $assignment, $match) ? (int) $match[1] : null;
        $device = null === $deviceId ? null : $this->access->deviceRow($deviceId);
        // A v642 device takes no new addresses; an address that hangs on one already may keep its assignment.
        if (null === $device || $device->nodeId !== $nodeId || ($device->isV642() && $address?->deviceId !== $device->id)) {
            throw Rejected::fields(['ids' => 'Bitte den Node oder ein Device dieses Nodes wählen.']);
        }

        return ['d', $device->id, DeviceRules::device(['name' => $device->name] + $input)];
    }

    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    private function write(\Closure $write): mixed
    {
        try {
            return $this->db->transactional($write);
        } catch (DatabaseException $exception) {
            throw DeviceRules::rejection($exception) ?? $exception;
        }
    }
}
