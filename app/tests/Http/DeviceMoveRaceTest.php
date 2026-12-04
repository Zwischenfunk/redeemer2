<?php

namespace App\Tests\Http;

use App\Device\Addresses;
use App\Device\DeviceAccess;
use App\Device\Devices;
use App\Member\Actor;
use App\Node\NodeAccess;
use App\Node\Rejected;
use App\Tests\Stack\StackTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A move reads its row before the transaction and locks the source and the target node in it. If another write moved
 * the row in between, the move must stop with Rejected and change nothing. The test moves the row just before the
 * transaction of the move starts. Runs on the real database in one outer transaction that is rolled back.
 */
final class DeviceMoveRaceTest extends StackTestCase
{
    /** testuser 3 manages alpha 1 and gamma 3. */
    private const TESTUSER = 3;

    /** @return iterable<string, array{string, bool}> */
    public static function concurrentMoves(): iterable
    {
        // The row went to beta 2, which testuser manages as Tech-C for this test: before the fix the move ran from an unlocked node.
        yield 'device to an own node' => ['device', true];
        // The row went to beta 2, which testuser does not manage: the source is foreign now.
        yield 'device to a foreign node' => ['device', false];
        yield 'IPv6 to an own node' => ['ip6', true];
        yield 'IPv6 to a foreign node' => ['ip6', false];
    }

    #[DataProvider('concurrentMoves')]
    public function testMoveStopsWhenTheRowLeftTheLockedSource(string $kind, bool $ownSource): void
    {
        $base = $this->db();
        $db = new class($base->getParams(), $base->getDriver(), $base->getConfiguration()) extends Connection {
            /** @var (\Closure(Connection): void)|null runs once, before the next transaction starts */
            public ?\Closure $beforeTransaction = null;

            public function beginTransaction(): void
            {
                $hook = $this->beforeTransaction;
                $this->beforeTransaction = null;
                if (null !== $hook) {
                    $hook($this);
                }
                parent::beginTransaction();
            }
        };
        $access = new DeviceAccess($db, new NodeAccess($db));
        $actor = new Actor(self::TESTUSER, self::TESTUSER, 'testuser', []);

        $db->beginTransaction();
        try {
            if ($ownSource) {
                $db->executeStatement('UPDATE nodes SET id_tech_c = ? WHERE id = 2', [self::TESTUSER]);
            }
            $db->executeStatement('UPDATE ip6 SET nodemaster = true WHERE id = 2');
            // Moves the row from alpha 1 to beta 2, as a concurrent write that commits first.
            $db->beforeTransaction = static function (Connection $db) use ($kind): void {
                $db->executeStatement('device' === $kind
                    ? 'UPDATE devices SET id_nodes = 2 WHERE id = 1'
                    : 'UPDATE ip6 SET id_devices = NULL, id_nodes = 2 WHERE id = 2');
            };
            try {
                'device' === $kind
                    ? (new Devices($db, $access))->move($actor, 1, ['id_nodes' => '3'])
                    : (new Addresses($db, $access))->move($actor, 2, ['id_nodes' => '3']);
                self::fail('The move ran from a node that it did not lock.');
            } catch (Rejected $rejected) {
                self::assertSame([], $rejected->errors);
                self::assertStringContainsString('inzwischen verschoben', $rejected->getMessage());
            }
            $expected = 'device' === $kind
                ? ['devices' => 2, 'ip6_node' => null, 'ip6_device' => 1]
                : ['devices' => 1, 'ip6_node' => 2, 'ip6_device' => null];
            self::assertSame($expected, [
                'devices' => (int) $db->fetchOne('SELECT id_nodes FROM devices WHERE id = 1'),
                'ip6_node' => self::nullableInt($db->fetchOne('SELECT id_nodes FROM ip6 WHERE id = 2')),
                'ip6_device' => self::nullableInt($db->fetchOne('SELECT id_devices FROM ip6 WHERE id = 2')),
            ]);
            // NodeMaster stays on: the move wrote nothing.
            self::assertTrue((bool) $db->fetchOne('SELECT nodemaster FROM ip6 WHERE id = 2'));
            self::assertTrue((bool) $db->fetchOne('SELECT nodemaster FROM devices WHERE id = 1'));
        } finally {
            $db->rollBack();
            $db->close();
        }
    }

    private static function nullableInt(mixed $value): ?int
    {
        return null === $value ? null : (int) $value;
    }
}
