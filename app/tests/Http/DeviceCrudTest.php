<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/** PAR-DEV-02, PAR-DEV-03, PAR-DEV-04 with their negative cases: main devices through the UI, as owner, Tech-C and foreign member. */
final class DeviceCrudTest extends DeviceTestCase
{
    /** PAR-DEV-02: insertdevice takes the first free main address in text order (10.12.0.10 before 10.12.0.4). */
    public function testOwnerCreatesADeviceWithTheFirstFreePoolAddress(): void
    {
        $path = self::path('devices', ['action' => 'insert', 'id_nodes' => 1]);
        $form = $this->loggedIn('testuser')->get($path)->getContent();
        self::assertStringContainsString('data-form="device-insert"', $form);
        self::assertMatchesRegularExpression('/name="smokeping" value="on"\s+checked/', $form);

        $response = $this->submit($this->loggedIn('testuser'), $path, 'device-insert', [
            'name' => 'alpha-r2', 'antenna' => 'Sektor', 'hardware' => ' ', 'ssid' => '', 'mac' => 'AA-BB-CC-DD-EE-0F', 'smokeping' => 'on',
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Das Device &quot;alpha-r2&quot; wurde angelegt.', $response->getContent());
        $id = (int) $this->db()->fetchOne("SELECT id FROM devices WHERE name = 'alpha-r2'");
        $device = $this->device($id);
        self::assertSame(['id_nodes' => 1, 'antenna' => 'Sektor', 'hardware' => null, 'ssid' => null, 'mac' => 'aa:bb:cc:dd:ee:0f', 'smokeping' => true, 'nodemaster' => false, 'ips_id' => 107, 'ip' => '10.12.0.10', 'usage' => 'main'],
            self::pick($device, 'id_nodes', 'antenna', 'hardware', 'ssid', 'mac', 'smokeping', 'nodemaster', 'ips_id', 'ip', 'usage'));
        self::assertNull($device['id_members'] ?? null);
    }

    /** PAR-DEV-02: the Tech-C manages the devices of the node; an empty MAC stays NULL, so two devices without MAC do not collide. */
    public function testTechContactCreatesDevicesWithoutMac(): void
    {
        $tech = $this->loggedIn('testtech');
        $path = self::path('devices', ['action' => 'insert', 'id_nodes' => 2]);
        foreach (['beta-r2', 'beta-r3'] as $name) {
            self::assertSame(200, $this->submit($tech, $path, 'device-insert', ['name' => $name, 'mac' => ''])->getStatusCode());
        }

        $rows = $this->db()->fetchAllAssociative("SELECT d.name, d.mac, d.smokeping, i.ip FROM devices d JOIN ips i ON i.id_devices = d.id WHERE d.name IN ('beta-r2', 'beta-r3') ORDER BY d.name");
        self::assertSame([
            ['name' => 'beta-r2', 'mac' => null, 'smokeping' => false, 'ip' => '10.12.0.10'],
            ['name' => 'beta-r3', 'mac' => null, 'smokeping' => false, 'ip' => '10.12.0.11'],
        ], $rows);
    }

    /** PAR-DEV-02-neg: without a free main address nothing is written. */
    public function testFullPoolRejectsTheDevice(): void
    {
        $this->db()->executeStatement("UPDATE ips SET id_nodes = 4 WHERE usage = 'main' AND id_devices IS NULL");
        $before = $this->state();

        $response = $this->submit($this->loggedIn('testuser'), self::path('devices', ['action' => 'insert', 'id_nodes' => 1]), 'device-insert', ['name' => 'alpha-r2']);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('Keine freie IPv4-Adresse im Pool.', $response->getContent(false));
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function invalidDevices(): iterable
    {
        yield 'no name' => [['name' => ''], 'name', 'Name: 1 bis 25 Zeichen'];
        yield 'leading hyphen' => [['name' => '-alpha'], 'name', 'Name: 1 bis 25 Zeichen'];
        yield 'dot' => [['name' => 'alpha.r2'], 'name', 'Name: 1 bis 25 Zeichen'];
        yield 'too long' => [['name' => str_repeat('a', 26)], 'name', 'Name: 1 bis 25 Zeichen'];
        yield 'bad mac' => [['name' => 'alpha-r3', 'mac' => '02:00:00:00:00'], 'mac', 'MAC-Adresse im Format'];
        yield 'long antenna' => [['name' => 'alpha-r3', 'antenna' => str_repeat('x', 256)], 'antenna', 'Höchstens 255 Zeichen.'];
        yield 'same name in other case' => [['name' => 'ALPHA-R1'], 'name', 'Diesen Namen hat schon ein Device dieses Nodes.'];
        yield 'mac of another device' => [['name' => 'alpha-r3', 'mac' => '02-00-00-00-00-01'], 'mac', 'Diese MAC-Adresse ist schon eingetragen.'];
    }

    /**
     * PAR-DEV-02-neg, PAR-DEV-03-neg: the server checks the input; the form comes back with the error and nothing is written.
     *
     * @param array<string, string> $fields
     */
    #[DataProvider('invalidDevices')]
    public function testInvalidInputIsRejected(array $fields, string $field, string $message): void
    {
        $second = (int) $this->db()->fetchOne("SELECT insertdevice(1, 'alpha-r2', NULL, NULL, NULL, NULL, 't')");
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $responses = [
            $this->submit($user, self::path('devices', ['action' => 'insert', 'id_nodes' => 1]), 'device-insert', $fields),
            $this->submit($user, self::path('devices', ['action' => 'update', 'id_nodes' => 1, 'id' => $second]), 'device-update', $fields),
        ];

        foreach ($responses as $response) {
            self::assertSame(422, $response->getStatusCode());
            $html = $response->getContent(false);
            self::assertStringContainsString($message, $html);
            self::assertMatchesRegularExpression('/name="'.$field.'"[^>]*aria-invalid="true"/', $html);
        }
        self::assertSame($before, $this->state());
    }

    /** PAR-DEV-03: updatedevice; the triggers give the bound IPv6 addresses the new name and keep one NodeMaster per node. */
    public function testOwnerUpdatesADevice(): void
    {
        $db = $this->db();
        $second = (int) $db->fetchOne("SELECT insertdevice(1, 'alpha-r2', NULL, NULL, NULL, NULL, 't')");
        $path = self::path('devices', ['action' => 'update', 'id_nodes' => 1, 'id' => $second]);
        $user = $this->loggedIn('testuser');
        $form = $user->get($path)->getContent();
        self::assertStringContainsString('value="alpha-r2"', $form);
        self::assertMatchesRegularExpression('/name="nodemaster" value="on"\s+>/', $form);

        $response = $this->submit($user, $path, 'device-update', ['name' => 'alpha-r2', 'ssid' => 'neu', 'nodemaster' => 'on']);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ssid' => 'neu', 'smokeping' => false, 'nodemaster' => true], self::pick($this->device($second), 'ssid', 'smokeping', 'nodemaster'));
        self::assertFalse($this->device(1)['nodemaster'] ?? null);

        $this->submit($user, self::path('devices', ['action' => 'update', 'id_nodes' => 1, 'id' => 1]), 'device-update', ['name' => 'alpha-r1x', 'mac' => '02:00:00:00:00:01', 'smokeping' => 'on']);
        self::assertSame('alpha-r1x', $this->device(1)['name'] ?? null);
        self::assertSame('alpha-r1x', $this->address(2)['name'] ?? null);
    }

    /** PAR-DEV-03: the Tech-C changes a device of the node. */
    public function testTechContactUpdatesADevice(): void
    {
        $path = self::path('devices', ['action' => 'update', 'id_nodes' => 2, 'id' => 2]);
        $response = $this->submit($this->loggedIn('testtech'), $path, 'device-update', ['name' => 'beta-r1', 'hardware' => 'Neu', 'nodemaster' => 'on']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Neu', $this->device(2)['hardware'] ?? null);
    }

    /** PAR-DEV-04: delete after a confirmation; the IPv4 address goes back to the pool, the IPv6 addresses stay on the node. */
    public function testDeleteAfterConfirmationKeepsTheIpv6AddressesOnTheNode(): void
    {
        $path = self::path('devices', ['action' => 'delete', 'id_nodes' => 1, 'id' => 1]);
        $user = $this->loggedIn('testuser');
        $page = $user->get($path);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('data-form="device-delete"', $page->getContent());
        self::assertNotNull($this->device(1));

        $response = $this->submit($user, $path, 'device-delete', []);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Das Device &quot;alpha-r1&quot; wurde gelöscht.', $response->getContent());
        self::assertNull($this->device(1));
        self::assertSame(['id_devices' => null, 'id_members' => null, 'id_nodes' => null], self::pick($this->ip(1), 'id_devices', 'id_members', 'id_nodes'));
        self::assertSame(['id_nodes' => 1, 'id_devices' => null, 'name' => 'alpha-r1'], self::pick($this->address(2), 'id_nodes', 'id_devices', 'name'));
    }

    /** @return iterable<string, array{string, array<string, int|string>, string}> write requests on alpha-r1 (node alpha) */
    public static function deviceWrites(): iterable
    {
        yield 'update' => ['device-update', ['action' => 'update', 'id_nodes' => 1, 'id' => 1], 'update'];
        yield 'delete' => ['device-delete', ['action' => 'delete', 'id_nodes' => 1, 'id' => 1], 'delete'];
        yield 'move' => ['device-move', ['action' => 'move', 'id_nodes' => 1, 'id' => 1], 'move'];
        yield 'insert' => ['device-insert', ['action' => 'insert', 'id_nodes' => 1], 'insert'];
    }

    /**
     * PAR-DEV-02-neg to PAR-DEV-05-neg: testtech is Tech-C of beta only. Pages and writes on alpha give 403 and change
     * nothing, also with a valid token from the own node.
     *
     * @param array<string, int|string> $query
     */
    #[DataProvider('deviceWrites')]
    public function testForeignMemberMayNotWrite(string $form, array $query, string $action): void
    {
        $before = $this->state();
        $tech = $this->loggedIn('testtech');
        $own = self::path('devices', ['action' => $action, 'id_nodes' => 2] + ('insert' === $action ? [] : ['id' => 2]));
        $path = self::path('devices', $query);

        self::assertSame(403, $tech->get($path)->getStatusCode());
        self::assertSame(403, $this->submitWithTokenFrom($tech, $own, $form, $path, ['name' => 'stolen', 'id_nodes' => '2'])->getStatusCode());
        self::assertSame(403, $this->loggedIn('testfriend')->get($path)->getStatusCode());
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{string, array<string, int|string>}> write requests of testuser on own objects */
    public static function tokenWrites(): iterable
    {
        foreach (self::deviceWrites() as $name => [, $query]) {
            yield 'device '.$name => ['devices', $query];
        }
        yield 'IPv6 update' => ['ip6', ['action' => 'update', 'id_nodes' => 1, 'id' => 2]];
        yield 'IPv6 delete' => ['ip6', ['action' => 'delete', 'id_nodes' => 1, 'id' => 2]];
        yield 'IPv6 move' => ['devices', ['action' => 'move6', 'id_nodes' => 1, 'id' => 2]];
        // gamma has no v642 device yet, so the limit does not stop the request before the token check.
        yield 'v642 insert' => ['v642', ['action' => 'insert', 'id_nodes' => 3]];
        yield 'v642 update' => ['v642', ['action' => 'update', 'id_nodes' => 1, 'id' => 4]];
        yield 'v642 delete' => ['v642', ['action' => 'delete', 'id_nodes' => 1, 'id' => 4]];
    }

    /**
     * PAR-DEV-02-neg to PAR-DEV-06-neg, PAR-IP6-02-neg, PAR-IP6-03-neg, PAR-V642-01-neg to PAR-V642-04-neg: the actor
     * manages the object, so only the missing, forged or foreign token gives the 403; nothing changes.
     *
     * @param array<string, int|string> $query
     */
    #[DataProvider('tokenWrites')]
    public function testWritesNeedAValidToken(string $section, array $query): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $path = self::path($section, $query);
        $fields = ['name' => 'alpha-r9', 'id_nodes' => '3', 'ids' => 'n-1', 'id_ips' => '201'];
        self::assertSame(200, $user->get($path)->getStatusCode());

        self::assertSame(403, $user->post($path, $fields)->getStatusCode());
        self::assertSame(403, $user->post($path, $fields + ['_csrf_token' => 'forged'])->getStatusCode());
        // A token of another form does not fit.
        self::assertSame(403, $this->submitWithTokenFrom($user, self::path('ip6', ['action' => 'insert', 'id_nodes' => 1]), 'ip6-insert', $path, $fields)->getStatusCode());
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{string, int}> */
    public static function wrongIds(): iterable
    {
        // The v642 device alpha-v642 belongs to section v642.
        yield 'v642 device update' => ['update', 4];
        yield 'v642 device delete' => ['delete', 4];
        yield 'v642 device move' => ['move', 4];
        yield 'unknown device' => ['update', 999];
        yield 'no id' => ['delete', 0];
    }

    /** PAR-DEV-03-neg, PAR-DEV-04-neg: the devices pages do not touch a v642 device; an unknown id is not found. */
    #[DataProvider('wrongIds')]
    public function testWrongDeviceIsNotFound(string $action, int $id): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $path = self::path('devices', ['action' => $action, 'id_nodes' => 1] + (0 === $id ? [] : ['id' => $id]));

        self::assertSame(404, $user->get($path)->getStatusCode());
        $token = $user->tokenFrom(self::path('devices', ['action' => $action, 'id_nodes' => 1, 'id' => 1]), 'device-'.$action);
        self::assertSame(404, $user->post($path, ['_csrf_token' => $token, 'name' => 'x', 'id_nodes' => '3'])->getStatusCode());
        self::assertSame($before, $this->state());
    }
}
