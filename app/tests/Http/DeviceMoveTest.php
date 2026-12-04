<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PAR-DEV-05, PAR-DEV-06 with their negative cases. A move locks the source and the target node in one transaction;
 * the actor must manage both, else nothing changes. testuser manages alpha 1 and gamma 3, testowner2 beta 2 and gamma 3.
 */
final class DeviceMoveTest extends DeviceTestCase
{
    /** PAR-DEV-05 (deviation A-15): the device keeps its IPv4 address; its IPv6 addresses go with it; NodeMaster goes off. */
    public function testOwnerMovesADeviceWithItsAddresses(): void
    {
        $this->db()->executeStatement('UPDATE ip6 SET nodemaster = true WHERE id = 2');
        $path = self::path('devices', ['action' => 'move', 'id_nodes' => 1, 'id' => 1]);
        $user = $this->loggedIn('testuser');
        $form = $user->get($path)->getContent();
        self::assertStringContainsString('data-form="device-move"', $form);
        self::assertMatchesRegularExpression('/<option value="1"\s+selected>alpha<\/option>/', $form);
        self::assertStringContainsString('<option value="3" >gamma</option>', $form);
        self::assertStringNotContainsString('>beta<', $form);

        $response = $this->submit($user, $path, 'device-move', ['id_nodes' => '3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('ist jetzt auf dem Node &quot;gamma&quot;.', $response->getContent());
        self::assertSame(['id_nodes' => 3, 'nodemaster' => false, 'ips_id' => 1, 'ip' => '10.12.0.1'], self::pick($this->device(1), 'id_nodes', 'nodemaster', 'ips_id', 'ip'));
        self::assertSame(['id_devices' => 1, 'id_nodes' => null, 'nodemaster' => false, 'name' => 'alpha-r1'], self::pick($this->address(2), 'id_devices', 'id_nodes', 'nodemaster', 'name'));
        // The node address of alpha stays.
        self::assertSame(1, $this->address(1)['id_nodes'] ?? null);
        self::assertStringContainsString('alpha-r1', self::tableRow($user->get(self::path('devices', ['id_nodes' => 3]))->getContent(), 'ipv6', 'ip6', 2));
    }

    /** PAR-DEV-05-neg (A-15): a bound IPv6 address that checkIp6Range mode 0 forbids on the target stops the whole move. */
    public function testBoundAddressOutsideTheTargetRangeStopsTheMove(): void
    {
        // The user block address of alpha hangs on alpha-r1; on gamma it is not allowed.
        $this->db()->executeStatement('UPDATE ip6 SET id_devices = 1, id_nodes = NULL WHERE id = 1');
        $before = $this->state();

        $response = $this->submit($this->loggedIn('testuser'), self::path('devices', ['action' => 'move', 'id_nodes' => 1, 'id' => 1]), 'device-move', ['id_nodes' => '3']);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('data-status="rejected"', $response->getContent(false));
        self::assertStringContainsString('Die IPv6-Adresse 2a02:61:1::1 am Device passt nicht zum Ziel-Node', $response->getContent(false));
        self::assertSame($before, $this->state());
    }

    /** PAR-DEV-05: owner of the source and Tech-C of the target. */
    public function testOwnerAndTechContactRightsAreEnough(): void
    {
        $response = $this->submit($this->loggedIn('testowner2'), self::path('devices', ['action' => 'move', 'id_nodes' => 2, 'id' => 2]), 'device-move', ['id_nodes' => '3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $this->device(2)['id_nodes'] ?? null);
    }

    /** @return iterable<string, array{string, array<string, int|string>, array<string, int|string>, string}> */
    public static function foreignMoves(): iterable
    {
        // testuser manages alpha but not beta.
        yield 'device to a foreign node' => ['testuser', ['action' => 'move', 'id_nodes' => 1, 'id' => 1], ['action' => 'move', 'id_nodes' => 1, 'id' => 1], '2'];
        yield 'device from a foreign node' => ['testuser', ['action' => 'move', 'id_nodes' => 1, 'id' => 1], ['action' => 'move', 'id_nodes' => 2, 'id' => 2], '1'];
        yield 'IPv6 to a foreign node' => ['testuser', ['action' => 'move6', 'id_nodes' => 1, 'id' => 2], ['action' => 'move6', 'id_nodes' => 1, 'id' => 2], '2'];
        // testowner2 manages beta and gamma, not alpha.
        yield 'IPv6 from a foreign node' => ['testowner2', ['action' => 'move', 'id_nodes' => 2, 'id' => 2], ['action' => 'move6', 'id_nodes' => 1, 'id' => 2], '3'];
    }

    /**
     * PAR-DEV-05-neg, PAR-DEV-06-neg: a foreign source or target gives 403 and the transaction changes nothing.
     *
     * @param array<string, int|string> $own   a move form of the actor, for a valid token
     * @param array<string, int|string> $query the move request
     */
    #[DataProvider('foreignMoves')]
    public function testForeignSourceOrTargetChangesNothing(string $member, array $own, array $query, string $target): void
    {
        $before = $this->state();
        $browser = $this->loggedIn($member);
        $tokenForm = 'move6' === $query['action'] ? 'ip6-move' : 'device-move';
        $ownPath = self::path('devices', 'ip6-move' === $tokenForm ? ['action' => 'move6', 'id_nodes' => 1, 'id' => 2] : $own);
        if ('testowner2' === $member) {
            // testowner2 has no movable IPv6 address yet: give beta one.
            $this->db()->fetchOne("SELECT insertip6('n', 2, '2a02:61:0:ff::22', 'beta-eui', 't', 't', 't', NULL, NULL, NULL, NULL)");
            $ownPath = self::path('devices', ['action' => 'move6', 'id_nodes' => 2, 'id' => (int) $this->db()->fetchOne("SELECT id FROM ip6 WHERE name = 'beta-eui'")]);
            $before = $this->state();
        }

        $response = $this->submitWithTokenFrom($browser, $ownPath, $tokenForm, self::path('devices', $query), ['id_nodes' => $target]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{string, int}> */
    public static function badTargets(): iterable
    {
        yield 'same node' => ['1', 422];
        yield 'proposal row' => ['-1', 422];
        yield 'no node' => ['', 422];
        yield 'unknown node' => ['999', 404];
    }

    /** PAR-DEV-05-neg, PAR-DEV-06-neg */
    #[DataProvider('badTargets')]
    public function testBadTargetChangesNothing(string $target, int $status): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        foreach ([['move', 1, 'device-move'], ['move6', 2, 'ip6-move']] as [$action, $id, $form]) {
            $response = $this->submit($user, self::path('devices', ['action' => $action, 'id_nodes' => 1, 'id' => $id]), $form, ['id_nodes' => $target]);
            self::assertSame($status, $response->getStatusCode());
        }
        self::assertSame($before, $this->state());
    }

    /** PAR-DEV-05-neg: a v642 device does not move; it belongs to section v642. */
    public function testV642DeviceDoesNotMove(): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $path = self::path('devices', ['action' => 'move', 'id_nodes' => 1, 'id' => 4]);

        self::assertSame(404, $user->get($path)->getStatusCode());
        self::assertSame(404, $this->submitWithTokenFrom($user, self::path('devices', ['action' => 'move', 'id_nodes' => 1, 'id' => 1]), 'device-move', $path, ['id_nodes' => '3'])->getStatusCode());
        self::assertSame($before, $this->state());
    }

    /** PAR-DEV-06: the address leaves its device and hangs on the target node; NodeMaster goes off. */
    public function testOwnerMovesAnIpv6Address(): void
    {
        $this->db()->executeStatement('UPDATE ip6 SET nodemaster = true WHERE id = 2');
        $path = self::path('devices', ['action' => 'move6', 'id_nodes' => 1, 'id' => 2]);
        $user = $this->loggedIn('testuser');
        self::assertStringContainsString('2a02:61:0:ff:0:ff:fe00:1', $user->get($path)->getContent());

        $response = $this->submit($user, $path, 'ip6-move', ['id_nodes' => '3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id_devices' => null, 'id_nodes' => 3, 'nodemaster' => false, 'name' => 'alpha-r1'], self::pick($this->address(2), 'id_devices', 'id_nodes', 'nodemaster', 'name'));
        self::assertSame(1, $this->device(1)['id_nodes'] ?? null);
    }

    /** PAR-DEV-06-neg: the user block address of a node and the v642 pair do not move. */
    public function testUserBlockAndV642PairDoNotMove(): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $token = $user->tokenFrom(self::path('devices', ['action' => 'move6', 'id_nodes' => 1, 'id' => 2]), 'ip6-move');

        $block = self::path('devices', ['action' => 'move6', 'id_nodes' => 1, 'id' => 1]);
        self::assertSame(409, $user->get($block)->getStatusCode());
        $response = $user->post($block, ['_csrf_token' => $token, 'id_nodes' => '3']);
        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('Userblock', $response->getContent(false));
        foreach ([4, 5] as $pair) {
            self::assertSame(404, $user->post(self::path('devices', ['action' => 'move6', 'id_nodes' => 1, 'id' => $pair]), ['_csrf_token' => $token, 'id_nodes' => '3'])->getStatusCode());
        }
        self::assertSame($before, $this->state());
    }

    /** PAR-DEV-06-neg: checkIp6Range mode 0 runs with the target node; an out-of-range address gives 422. */
    public function testAddressMustFitTheTargetNode(): void
    {
        $this->db()->executeStatement("UPDATE ip6 SET ip6 = '2a02:61:0:1::5' WHERE id = 2");
        $before = $this->state();
        $path = self::path('devices', ['action' => 'move6', 'id_nodes' => 1, 'id' => 2]);

        $response = $this->submit($this->loggedIn('testuser'), $path, 'ip6-move', ['id_nodes' => '3']);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('IPv6-Adresse (2a02:61:0:1::5 | 3) nicht erlaubt', $response->getContent(false));
        self::assertSame($before, $this->state());
    }
}
