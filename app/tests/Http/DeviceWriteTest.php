<?php

namespace App\Tests\Http;

use App\Device\Addresses;
use App\Device\Devices;
use App\Infrastructure\DatabaseConnectionFactory;
use App\Member\Actor;
use App\Tests\Stack\StackTestCase;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The write convention of #7 for devices: every write locks its node (for a move: source and target) before it reads
 * or changes devices, ips or ip6 in the same transaction. Runs on the real database; nothing is committed.
 */
final class DeviceWriteTest extends StackTestCase
{
    private static function actor(int $memberId): Actor
    {
        return new Actor($memberId, $memberId, 'member'.$memberId, []);
    }

    /** @return iterable<string, array{\Closure(Devices, Addresses): mixed}> each write on node alpha 1, by its owner testuser 3 */
    public static function writes(): iterable
    {
        // Calls the device insert write as the owner of alpha.
        yield 'device insert' => [static fn (Devices $devices) => $devices->create(self::actor(3), 1, ['name' => 'alpha-r2'])];
        // Calls the device update write as the owner of alpha.
        yield 'device update' => [static fn (Devices $devices) => $devices->update(self::actor(3), 1, ['name' => 'alpha-r1'])];
        // Calls the device delete write as the owner of alpha.
        yield 'device delete' => [static fn (Devices $devices) => $devices->delete(self::actor(3), 1)];
        // Calls the device move write as the owner of alpha; alpha 1 is the lower id, so the move locks it first.
        yield 'device move' => [static fn (Devices $devices) => $devices->move(self::actor(3), 1, ['id_nodes' => '3'])];
        // Calls the v642 insert write as the owner of alpha.
        yield 'v642 insert' => [static fn (Devices $devices) => $devices->createV642(self::actor(3), 1, ['name' => 'alpha-v2', 'id_ips' => '201'])];
        // Calls the v642 update write as the owner of alpha.
        yield 'v642 update' => [static fn (Devices $devices) => $devices->updateV642(self::actor(3), 4, ['name' => 'alpha-v642', 'id_ips' => '201'])];
        // Calls the v642 delete write as the owner of alpha.
        yield 'v642 delete' => [static fn (Devices $devices) => $devices->deleteV642(self::actor(3), 4)];
        // Calls the ip6 insert write as the owner of alpha.
        yield 'ip6 insert' => [static fn (Devices $devices, Addresses $addresses) => $addresses->create(self::actor(3), 1, ['ids' => 'n-1', 'ip6' => '2a02:61:1::30', 'name' => 'x'])];
        // Calls the ip6 update write as the owner of alpha.
        yield 'ip6 update' => [static fn (Devices $devices, Addresses $addresses) => $addresses->update(self::actor(3), 1, ['ids' => 'n-1', 'name' => 'x'])];
        // Calls the ip6 delete write as the owner of alpha.
        yield 'ip6 delete' => [static fn (Devices $devices, Addresses $addresses) => $addresses->delete(self::actor(3), 1)];
        // Calls the ip6 move write as the owner of alpha.
        yield 'ip6 move' => [static fn (Devices $devices, Addresses $addresses) => $addresses->move(self::actor(3), 2, ['id_nodes' => '3'])];
    }

    /** @param \Closure(Devices, Addresses): mixed $write */
    #[DataProvider('writes')]
    public function testWritesLockTheNodeFirst(\Closure $write): void
    {
        $db = $this->db();
        $state = 'SELECT (SELECT json_agg(d ORDER BY id) FROM devices d)::text, (SELECT json_agg(i ORDER BY id) FROM ip6 i)::text, (SELECT json_agg(p ORDER BY id) FROM ips p)::text';
        $before = $db->fetchNumeric($state);
        $other = DatabaseConnectionFactory::create((string) getenv('DATABASE_URL'));
        $other->beginTransaction();
        $other->fetchFirstColumn('SELECT id FROM nodes WHERE id = 1 FOR UPDATE');
        $db->executeStatement("SET lock_timeout = '300ms'");

        try {
            $write(self::getContainer()->get(Devices::class), self::getContainer()->get(Addresses::class));
            self::fail('The write did not wait for the lock on its node.');
        } catch (DriverException $exception) {
            // 55P03 lock_not_available: the write was still waiting for the node when the timeout struck.
            self::assertSame('55P03', $exception->getSQLState());
            self::assertStringEndsWith(' FOR UPDATE', $exception->getQuery()?->getSQL() ?? '');
            self::assertSame([1], $exception->getQuery()?->getParams());
        } finally {
            $db->executeStatement('RESET lock_timeout');
            $other->rollBack();
            $other->close();
        }
        self::assertFalse($db->isTransactionActive());
        self::assertSame($before, $db->fetchNumeric($state));
    }
}
