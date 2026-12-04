<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PAR-V642-01 to PAR-V642-05 with their negative cases. alpha 1 has the v642 device 4 (185.194.20.1, ips 4) with the
 * derived pair ip6 4 (s-alpha-v642) and ip6 5 (alpha-v642); the free v642 pool is ips 201 to 220.
 */
final class V642Test extends DeviceTestCase
{
    private const FLAGS = ['smokeping' => 'on', 'dns_forward' => 'on', 'dns_reverse' => 'on'];

    /** @return list<array<string, mixed>> the IPv6 pair of a device, the s- row first */
    private function pair(int $deviceId): array
    {
        return $this->db()->fetchAllAssociative('SELECT ip6, name, smokeping, nodemaster FROM ip6 WHERE id_devices = ? ORDER BY ip6', [$deviceId]);
    }

    /** PAR-V642-01, PAR-V642-02: the Tech-C picks a free pool address; the device gets the derived pair. */
    public function testTechContactCreatesAV642Device(): void
    {
        $path = self::path('v642', ['action' => 'insert', 'id_nodes' => 2]);
        $tech = $this->loggedIn('testtech');
        $form = $tech->get($path)->getContent();
        self::assertStringContainsString('data-form="v642-insert"', $form);
        self::assertSame(5, substr_count($form, ' - neu/frei</option>'));
        self::assertStringNotContainsString('185.194.20.1 -', $form);

        $response = $this->submit($tech, $path, 'v642-insert', ['name' => 'beta-v642', 'id_ips' => '201'] + self::FLAGS);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Das v642-Device &quot;beta-v642&quot; wurde angelegt.', $response->getContent());
        $id = (int) $this->db()->fetchOne("SELECT id FROM devices WHERE name = 'beta-v642'");
        self::assertSame(['id_nodes' => 2, 'ips_id' => 201, 'ip' => '185.194.20.2', 'usage' => 'v642'], self::pick($this->device($id), 'id_nodes', 'ips_id', 'ip', 'usage'));
        self::assertSame([
            ['ip6' => '2a02:61:0:ee:0:ffff:b9c2:1402', 'name' => 's-beta-v642', 'smokeping' => false, 'nodemaster' => false],
            ['ip6' => '2a02:61:0:ee:1:ffff:b9c2:1402', 'name' => 'beta-v642', 'smokeping' => true, 'nodemaster' => false],
        ], $this->pair($id));
    }

    /** PAR-V642-05: the limit is one v642 device per node; the form and the post say so and nothing changes. */
    public function testLimitStopsASecondDevice(): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $path = self::path('v642', ['action' => 'insert', 'id_nodes' => 1]);
        self::assertSame(409, $user->get($path)->getStatusCode());
        self::assertStringNotContainsString('action=insert', self::table($user->get(self::path('devices', ['id_nodes' => 1]))->getContent(), 'ipv4'));

        $response = $this->submitWithTokenFrom($user, self::path('v642', ['action' => 'insert', 'id_nodes' => 3]), 'v642-insert', $path, ['name' => 'alpha-v2', 'id_ips' => '201']);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('maximale Anzahl an v642-Adresse', $response->getContent(false));
        self::assertSame($before, $this->state());
    }

    /** PAR-V642-02, PAR-V642-05: an admin may go over the limit. */
    public function testAdminMayGoOverTheLimit(): void
    {
        $node = (int) $this->db()->fetchOne("SELECT insertnode(1, 'admin9', NULL, NULL, NULL, NULL, NULL, NULL, 'f')");
        $this->db()->fetchOne("SELECT insertv642(?, 202, 'admin9-a', 't', 't', 't')", [$node]);
        $path = self::path('v642', ['action' => 'insert', 'id_nodes' => $node]);

        $response = $this->submit($this->loggedIn('testadmin'), $path, 'v642-insert', ['name' => 'admin9-b', 'id_ips' => '203']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, (int) $this->db()->fetchOne("SELECT count(*) FROM devices d JOIN ips i ON i.id_devices = d.id WHERE i.usage = 'v642' AND d.id_nodes = ?", [$node]));
    }

    /** @return iterable<string, array{string}> */
    public static function takenAddresses(): iterable
    {
        yield 'used v642 address' => ['4'];
        yield 'main pool address' => ['101'];
        yield 'unknown address' => ['99999'];
        yield 'no address' => [''];
    }

    /** PAR-V642-02-neg: the server checks that id_ips is a free v642 address. */
    #[DataProvider('takenAddresses')]
    public function testOnlyAFreePoolAddressIsTaken(string $ipsId): void
    {
        $before = $this->state();

        $response = $this->submit($this->loggedIn('testtech'), self::path('v642', ['action' => 'insert', 'id_nodes' => 2]), 'v642-insert', ['name' => 'beta-v642', 'id_ips' => $ipsId]);

        self::assertSame(422, $response->getStatusCode());
        self::assertMatchesRegularExpression('/id="f-id_ips"[^>]*aria-invalid="true"/', $response->getContent(false));
        self::assertSame($before, $this->state());
    }

    /** PAR-V642-01, PAR-V642-02-neg: with an empty pool the form says so and cannot be sent. */
    public function testEmptyPool(): void
    {
        $this->db()->executeStatement("UPDATE ips SET id_nodes = 4 WHERE usage = 'v642' AND id_devices IS NULL");
        $before = $this->state();
        $path = self::path('v642', ['action' => 'insert', 'id_nodes' => 2]);
        $tech = $this->loggedIn('testtech');
        $form = $tech->get($path)->getContent();
        self::assertStringContainsString('Im v642-Pool ist keine Adresse mehr frei.', $form);
        self::assertStringContainsString('<button type="submit" disabled>', $form);

        self::assertSame(422, $this->submit($tech, $path, 'v642-insert', ['name' => 'beta-v642', 'id_ips' => '201'])->getStatusCode());
        self::assertSame($before, $this->state());
    }

    /** PAR-V642-03 case a: the same address changes the device in place; NodeMaster is loaded and saved (O-13). */
    public function testUpdateWithTheSameAddressKeepsTheDevice(): void
    {
        $this->db()->executeStatement('UPDATE devices SET nodemaster = true WHERE id = 4');
        $path = self::path('v642', ['action' => 'update', 'id_nodes' => 1, 'id' => 4]);
        $user = $this->loggedIn('testuser');
        $form = $user->get($path)->getContent();
        self::assertMatchesRegularExpression('/name="nodemaster" value="on"\s+checked/', $form);
        self::assertMatchesRegularExpression('/<option value="4"\s+selected>185\.194\.20\.1 - aktuell<\/option>/', $form);

        $response = $this->submit($user, $path, 'v642-update', ['name' => 'alpha-x', 'id_ips' => '4', 'smokeping' => 'on', 'nodemaster' => 'on']);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Das v642-Device &quot;alpha-x&quot; wurde geändert.', $response->getContent());
        self::assertSame(['name' => 'alpha-x', 'nodemaster' => true, 'ips_id' => 4], self::pick($this->device(4), 'name', 'nodemaster', 'ips_id'));
        $pair = $this->pair(4);
        self::assertSame(['s-alpha-x', 'alpha-x'], array_column($pair, 'name'));
        self::assertSame(['2a02:61:0:ee:0:ffff:b9c2:1401', '2a02:61:0:ee:1:ffff:b9c2:1401'], array_column($pair, 'ip6'));
    }

    /** PAR-V642-03 case b: another address makes a new device; the old address goes back to the pool. */
    public function testUpdateWithAnotherAddressRecreatesTheDevice(): void
    {
        $this->db()->executeStatement('UPDATE devices SET nodemaster = true WHERE id = 4');

        $response = $this->submit($this->loggedIn('testuser'), self::path('v642', ['action' => 'update', 'id_nodes' => 1, 'id' => 4]), 'v642-update',
            ['name' => 'alpha-v642', 'id_ips' => '201', 'nodemaster' => 'on'] + self::FLAGS);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('hat eine neue IPv4-Adresse und wurde dafür neu angelegt', $response->getContent());
        self::assertNull($this->device(4));
        self::assertSame(['id_devices' => null, 'id_nodes' => null], self::pick($this->ip(4), 'id_devices', 'id_nodes'));
        $id = (int) $this->ip(201)['id_devices'];
        self::assertNotSame(4, $id);
        self::assertSame(['id_nodes' => 1, 'name' => 'alpha-v642', 'nodemaster' => false], self::pick($this->device($id), 'id_nodes', 'name', 'nodemaster'));
        self::assertSame(['2a02:61:0:ee:0:ffff:b9c2:1402', '2a02:61:0:ee:1:ffff:b9c2:1402'], array_column($this->pair($id), 'ip6'));
        self::assertSame([], $this->db()->fetchFirstColumn('SELECT id FROM ip6 WHERE id IN (4, 5)'));
    }

    /** PAR-V642-03 case c (deviation A-5): with other IPv6 addresses on the device an address change stops; nothing changes. */
    public function testAddressChangeStopsWithOtherIpv6Addresses(): void
    {
        $this->db()->fetchOne("SELECT insertip6('d', 4, '2a02:61:0:ff::4', 'x', 't', 't', 't', NULL, NULL, NULL, NULL)");
        $before = $this->state();

        $response = $this->submit($this->loggedIn('testuser'), self::path('v642', ['action' => 'update', 'id_nodes' => 1, 'id' => 4]), 'v642-update',
            ['name' => 'alpha-v642', 'id_ips' => '201']);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('IP-Wechsel nicht möglich', $response->getContent(false));
        self::assertSame($before, $this->state());
    }

    /** PAR-V642-03-neg: a taken address or a main device gives no change. */
    public function testUpdateRejectsTakenAddressesAndMainDevices(): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $path = self::path('v642', ['action' => 'update', 'id_nodes' => 1, 'id' => 4]);

        self::assertSame(422, $this->submit($user, $path, 'v642-update', ['name' => 'alpha-v642', 'id_ips' => '101'])->getStatusCode());
        self::assertSame(404, $user->get(self::path('v642', ['action' => 'update', 'id_nodes' => 1, 'id' => 1]))->getStatusCode());
        self::assertSame(404, $this->submitWithTokenFrom($user, $path, 'v642-update', self::path('v642', ['action' => 'update', 'id_nodes' => 1, 'id' => 1]), ['name' => 'x', 'id_ips' => '201'])->getStatusCode());
        self::assertSame($before, $this->state());
    }

    /** PAR-V642-04: delete removes the device and its pair; the address goes back to the pool. */
    public function testOwnerDeletesAV642Device(): void
    {
        $path = self::path('v642', ['action' => 'delete', 'id_nodes' => 1, 'id' => 4]);
        $user = $this->loggedIn('testuser');
        self::assertSame(200, $user->get($path)->getStatusCode());
        self::assertNotNull($this->device(4));

        $response = $this->submit($user, $path, 'v642-delete', []);

        self::assertSame(200, $response->getStatusCode());
        self::assertNull($this->device(4));
        self::assertSame([], $this->pair(4));
        self::assertNull($this->ip(4)['id_devices'] ?? null);
    }

    /** PAR-V642-01-neg to PAR-V642-04-neg: foreign members get 403; nothing changes. */
    public function testForeignMemberIsDenied(): void
    {
        $before = $this->state();
        $browser = $this->loggedIn('testtech');
        $token = $browser->tokenFrom(self::path('v642', ['action' => 'insert', 'id_nodes' => 4]), 'v642-insert');
        foreach (['insert' => [], 'update' => ['id' => 4], 'delete' => ['id' => 4]] as $action => $id) {
            $path = self::path('v642', ['action' => $action, 'id_nodes' => 1] + $id);
            self::assertSame(403, $browser->get($path)->getStatusCode(), $action);
            self::assertSame(403, $browser->post($path, ['_csrf_token' => $token, 'name' => 'x', 'id_ips' => '201'])->getStatusCode(), $action);
            self::assertSame(403, $this->loggedIn('testfriend')->get($path)->getStatusCode(), $action);
        }
        self::assertSame($before, $this->state());
    }
}
