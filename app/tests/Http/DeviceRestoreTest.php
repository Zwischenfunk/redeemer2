<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\Depends;

/**
 * Device tests write devices, ips and ip6 through the web server, outside any test transaction. HttpStackTestCase
 * must put these tables back, also when a test deleted a seed device with its addresses or recreated a v642 device.
 */
final class DeviceRestoreTest extends HttpStackTestCase
{
    private const STATE = <<<'SQL'
        SELECT (SELECT json_agg(t ORDER BY id) FROM devices t)::text
            || (SELECT json_agg(t ORDER BY id) FROM ips t)::text
            || (SELECT json_agg(t ORDER BY id) FROM ip6 t)::text
            || (SELECT string_agg(last_value || '/' || is_called, ',') FROM (
                    SELECT last_value, is_called FROM devices_id_seq UNION ALL SELECT last_value, is_called FROM ips_id_seq
                    UNION ALL SELECT last_value, is_called FROM ip6_id_seq) s)
        SQL;

    private static string $seed = '';

    public function testATestMayRecreateMoveAndDeleteDevicesAndAddresses(): void
    {
        $db = $this->db();
        self::$seed = (string) $db->fetchOne(self::STATE);
        // A new node with a device and an address, an IP change of the v642 device, and seed rows gone or changed.
        $db->executeStatement("INSERT INTO nodes (id, name, map, id_members, id_tech_c) VALUES (nextval('nodes_id_seq'), 'restore9', false, 8, 8)");
        $node = (int) $db->fetchOne("SELECT id FROM nodes WHERE name = 'restore9'");
        $device = (int) $db->fetchOne("SELECT insertdevice(?, 'leak', NULL, NULL, NULL, NULL, 't')", [$node]);
        $db->executeStatement("SELECT insertip6('d', ?, '2a02:61:0:ff::99', 'leak', 't', 't', 't', NULL, NULL, NULL, NULL)", [$device]);
        $db->executeStatement("SELECT updatev642(4, 205, 'alpha-v642', 't', 't', 't', 't')");
        $db->executeStatement('UPDATE ip6 SET id_devices = NULL, id_nodes = 1 WHERE id_devices = 1');
        $db->executeStatement('SELECT deletedevice(1)');
        $db->executeStatement("UPDATE devices SET nodemaster = false, id_nodes = 3, name = 'renamed' WHERE id = 2");
        $db->executeStatement('DELETE FROM ip6 WHERE id = 3');

        self::assertNotSame(self::$seed, $db->fetchOne(self::STATE));
    }

    #[Depends('testATestMayRecreateMoveAndDeleteDevicesAndAddresses')]
    public function testTheNextTestStartsWithTheSeededRowsAgain(): void
    {
        self::assertSame(self::$seed, $this->db()->fetchOne(self::STATE));
        self::assertFalse($this->db()->fetchOne("SELECT id FROM nodes WHERE name = 'restore9'"));
    }
}
