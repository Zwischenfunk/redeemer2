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
 * Create, change, delete and move main devices and v642 devices through the unchanged database routines.
 * Every write is one transaction: lock the node (or both nodes of a move), check, write, commit (see DeviceAccess).
 * A Rejected with field errors is an input error; a Rejected without field errors is a failed precondition.
 */
final readonly class Devices
{
    /** MAX_642 of the legacy config: v642 devices per node. Admins may add more on nodes they manage. */
    public const MAX_V642 = 1;
    /** Key of the transaction lock that serialises the routines that take an IPv4 address from a pool. */
    private const POOL_LOCK = 642_000_009;

    public function __construct(private Connection $db, private DeviceAccess $access)
    {
    }

    /**
     * insertdevice: a main device with the first free address of the main pool.
     *
     * @param array<string, mixed> $input
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function create(Actor $actor, int $nodeId, array $input): void
    {
        $values = DeviceRules::device($input);
        // Locks the node, checks the rights and writes in one transaction.
        $this->write(function () use ($actor, $nodeId, $values): void {
            $this->access->nodes($actor, $nodeId);
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(?)', [self::POOL_LOCK]);
            $this->db->fetchOne('SELECT insertdevice(?, ?, ?, ?, ?, ?, ?)', [
                $nodeId, $values['name'], $values['antenna'], $values['hardware'], $values['ssid'], $values['mac'], self::flag($values['smokeping']),
            ]);
        });
    }

    /**
     * updatedevice. The database triggers keep one NodeMaster per node and give the bound IPv6 addresses the device name.
     *
     * @param array<string, mixed> $input
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function update(Actor $actor, int $id, array $input): void
    {
        $values = DeviceRules::device($input);
        // Locks the node, checks the rights and writes in one transaction.
        $this->write(function () use ($actor, $id, $values, $input): void {
            $this->access->device($actor, $id, false, lock: true);
            $this->db->executeStatement('SELECT updatedevice(?, ?, ?, ?, ?, ?, ?, ?)', [
                $id, $values['name'], $values['antenna'], $values['hardware'], $values['ssid'], $values['mac'],
                self::flag($values['smokeping']), self::flag(NodeRules::checked($input['nodemaster'] ?? null)),
            ]);
        });
    }

    /**
     * deletedevice. The IPv6 addresses of the device stay on its node, as in legacy; the IPv4 address goes back to the pool.
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function delete(Actor $actor, int $id): Device
    {
        // Locks the node, checks the rights and writes in one transaction.
        return $this->write(function () use ($actor, $id): Device {
            [$device] = $this->access->device($actor, $id, false, lock: true);
            $this->db->executeStatement('UPDATE ip6 SET id_devices = NULL, id_nodes = ? WHERE id_devices = ?', [$device->nodeId, $id]);
            $this->db->executeStatement('SELECT deletedevice(?)', [$id]);

            return $device;
        });
    }

    /**
     * Moves a main device with its IPv4 address and its bound IPv6 addresses to another node of the actor.
     * The device and its IPv6 addresses stop being NodeMaster, as the target node can have one already.
     * Each bound IPv6 address must be allowed on the target node (checkIp6Range mode 0), else nothing moves.
     *
     * @param array<string, mixed> $input id_nodes: the target node
     *
     * @return array{Device, Node} the device before the move and the target node
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function move(Actor $actor, int $id, array $input): array
    {
        [$device] = $this->access->device($actor, $id, false);
        $targetId = self::target($input, $device->nodeId);

        // Locks the node, checks the rights and writes in one transaction.
        return $this->write(function () use ($actor, $id, $device, $targetId): array {
            $nodes = $this->access->nodes($actor, $device->nodeId, $targetId);
            $this->access->deviceOn($id, false, $device->nodeId, lock: true);
            foreach ($this->db->fetchFirstColumn('SELECT ip6 FROM ip6 WHERE id_devices = ? ORDER BY id FOR UPDATE', [$id]) as $address) {
                if (null !== DeviceRules::rangeError((string) $address, $targetId)) {
                    throw new Rejected(sprintf('Das Device wurde nicht verschoben: Die IPv6-Adresse %s am Device passt nicht zum Ziel-Node. Bitte die Adresse zuerst löschen oder an den Node hängen.', $address));
                }
            }
            $this->db->executeStatement('UPDATE devices SET nodemaster = false, id_nodes = ? WHERE id = ?', [$targetId, $id]);
            $this->db->executeStatement('UPDATE ip6 SET nodemaster = false WHERE id_devices = ?', [$id]);

            return [$device, $nodes[$targetId]];
        });
    }

    /**
     * insertv642: a v642 device with the chosen free v642 address and the two IPv6 addresses derived from it.
     *
     * @param array<string, mixed> $input
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function createV642(Actor $actor, int $nodeId, array $input): void
    {
        $values = self::v642($input);
        // Locks the node, checks the rights and writes in one transaction.
        $this->write(function () use ($actor, $nodeId, $values): void {
            $this->access->nodes($actor, $nodeId);
            if (!$this->mayAddV642($actor, $nodeId)) {
                throw new Rejected('Dieser Node hat bereits die maximale Anzahl an v642-Adresse angelegt.');
            }
            $this->db->executeQuery('SELECT pg_advisory_xact_lock(?)', [self::POOL_LOCK]);
            $this->assertFree($values['id_ips']);
            $this->db->fetchOne('SELECT insertv642(?, ?, ?, ?, ?, ?)', [
                $nodeId, $values['id_ips'], $values['name'], self::flag($values['smokeping']), self::flag($values['dns_forward']), self::flag($values['dns_reverse']),
            ]);
        });
    }

    /** True if the node has fewer than MAX_V642 v642 devices or the actor is an admin. */
    public function mayAddV642(Actor $actor, int $nodeId): bool
    {
        $count = (int) $this->db->fetchOne(
            "SELECT count(*) FROM devices d JOIN ips i ON i.id_devices = d.id WHERE i.usage = 'v642' AND d.id_nodes = ?",
            [$nodeId],
        );

        return $count < self::MAX_V642 || $actor->isAdmin();
    }

    /**
     * updatev642. With the same IPv4 address it changes the device in place. With another address the routine deletes
     * the device with all its IPv6 addresses and creates it again (new id, NodeMaster off). This stops with Rejected
     * while other IPv6 addresses than the derived pair hang on the device, as the routine would delete them too.
     *
     * @param array<string, mixed> $input
     *
     * @return int the device id after the change
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function updateV642(Actor $actor, int $id, array $input): int
    {
        $values = self::v642($input);

        // Locks the node, checks the rights and writes in one transaction.
        return $this->write(function () use ($actor, $id, $values, $input): int {
            [$device] = $this->access->device($actor, $id, true, lock: true);
            if ($values['id_ips'] !== $device->ipsId) {
                $this->db->executeQuery('SELECT pg_advisory_xact_lock(?)', [self::POOL_LOCK]);
                $this->assertFree($values['id_ips']);
                $others = (int) $this->db->fetchOne('SELECT count(*) FROM ip6 i WHERE i.id_devices = ? AND NOT '.DeviceAccess::V642_PAIR, [$id]);
                if ($others > 0) {
                    throw new Rejected('IP-Wechsel nicht möglich: Am Gerät hängen weitere IPv6-Adressen. Bitte diese zuerst entfernen oder an den Node hängen.');
                }
            }
            $this->db->executeStatement('SELECT updatev642(?, ?, ?, ?, ?, ?, ?)', [
                $id, $values['id_ips'], $values['name'], self::flag($values['smokeping']), self::flag($values['dns_forward']),
                self::flag($values['dns_reverse']), self::flag(NodeRules::checked($input['nodemaster'] ?? null)),
            ]);

            return (int) $this->db->fetchOne('SELECT id_devices FROM ips WHERE id = ?', [$values['id_ips']]);
        });
    }

    /**
     * deletev642: the device with all its IPv6 addresses. The IPv4 address goes back to the pool.
     *
     * @throws NotFound
     * @throws Denied
     * @throws Rejected
     */
    public function deleteV642(Actor $actor, int $id): Device
    {
        // Locks the node, checks the rights and writes in one transaction.
        return $this->write(function () use ($actor, $id): Device {
            [$device] = $this->access->device($actor, $id, true, lock: true);
            $this->db->executeStatement('SELECT deletev642(?)', [$id]);

            return $device;
        });
    }

    /**
     * The target node of a move: a real node other than the source.
     *
     * @param array<string, mixed> $input
     *
     * @throws Rejected
     */
    public static function target(array $input, int $sourceId): int
    {
        $targetId = DeviceRules::id($input, 'id_nodes');
        if (null === $targetId) {
            throw Rejected::fields(['id_nodes' => 'Bitte einen Node wählen.']);
        }

        return $targetId === $sourceId ? throw Rejected::fields(['id_nodes' => 'Der Eintrag ist schon auf diesem Node. Bitte einen anderen Node wählen.']) : $targetId;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{name: string, id_ips: int, smokeping: bool, dns_forward: bool, dns_reverse: bool}
     *
     * @throws Rejected
     */
    private static function v642(array $input): array
    {
        $errors = [];
        $name = DeviceRules::text($input, 'name') ?? '';
        if (1 !== preg_match(NodeRules::NAME, $name)) {
            $errors['name'] = 'Name: 1 bis 25 Zeichen aus a-z, 0-9 und Bindestrich, nicht am Anfang oder Ende.';
        }
        $ipsId = DeviceRules::id($input, 'id_ips');
        if (null === $ipsId) {
            $errors['id_ips'] = 'Bitte eine IPv4-Adresse wählen.';
        }
        if ([] !== $errors || null === $ipsId) {
            throw Rejected::fields($errors);
        }

        return [
            'name' => $name, 'id_ips' => $ipsId, 'smokeping' => NodeRules::checked($input['smokeping'] ?? null),
            'dns_forward' => NodeRules::checked($input['dns_forward'] ?? null), 'dns_reverse' => NodeRules::checked($input['dns_reverse'] ?? null),
        ];
    }

    /** @throws Rejected unless the id is a free address of the v642 pool */
    private function assertFree(int $ipsId): void
    {
        $free = $this->db->fetchOne(
            "SELECT EXISTS (SELECT FROM ips WHERE id = ? AND usage = 'v642' AND id_devices IS NULL AND id_nodes IS NULL AND id_members IS NULL)",
            [$ipsId],
        );
        if (!$free) {
            throw Rejected::fields(['id_ips' => 'Diese IPv4-Adresse ist keine freie v642-Adresse.']);
        }
    }

    /**
     * Runs the write in one transaction. Known database errors become Rejected; the transaction is rolled back.
     *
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

    /** A boolean argument as PostgreSQL text; an untyped PHP false binds as an empty string. */
    public static function flag(bool $value): string
    {
        return $value ? 't' : 'f';
    }
}
