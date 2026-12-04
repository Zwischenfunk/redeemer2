<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/** PAR-IP6-01 to PAR-IP6-05 with their negative cases: IPv6 addresses through the UI, as owner, Tech-C and foreign member. */
final class AddressTest extends DeviceTestCase
{
    private const FLAGS = ['dns_forward' => 'on', 'dns_reverse' => 'on', 'smokeping' => 'on'];

    /** PAR-IP6-01: an address of the node; the input is normalised to the lowercase short form. */
    public function testOwnerCreatesANodeAddress(): void
    {
        $path = self::path('ip6', ['action' => 'insert', 'id_nodes' => 1]);
        $user = $this->loggedIn('testuser');
        $form = $user->get($path)->getContent();
        self::assertStringContainsString('data-form="ip6-insert"', $form);
        self::assertStringContainsString('<option value="n-1"', $form);
        self::assertStringContainsString('<option value="d-1" data-name="alpha-r1"', $form);
        self::assertStringNotContainsString('value="d-4"', $form);

        $response = $this->submit($user, $path, 'ip6-insert', ['ids' => 'n-1', 'ip6' => '2A02:61:1:0:0:0:0:22', 'name' => 'alpha-ap', 'dns_forward' => 'on']);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Die IPv6-Adresse wurde angelegt.', $response->getContent());
        self::assertSame(['id_nodes' => 1, 'id_devices' => null, 'name' => 'alpha-ap', 'dns_forward' => true, 'dns_reverse' => false, 'smokeping' => false],
            self::pick($this->addressAt('2a02:61:1::22'), 'id_nodes', 'id_devices', 'name', 'dns_forward', 'dns_reverse', 'smokeping'));
    }

    /**
     * PAR-IP6-05: the insert form offers the EUI-64 helper of devices.js (computed in tests/Js/devices.test.cjs), and
     * the server accepts the address the helper proposes for a MAC.
     */
    public function testInsertFormOffersTheEui64Helper(): void
    {
        $path = self::path('ip6', ['action' => 'insert', 'id_nodes' => 1]);
        $user = $this->loggedIn('testuser');
        $form = $user->get($path)->getContent();
        self::assertStringContainsString('<button type="button" data-propose="eui64">EUI-64 aus der MAC</button>', $form);
        self::assertStringContainsString('<script src="/wien/assets/devices.js"', $form);
        self::assertSame(200, $user->get('/assets/devices.js')->getStatusCode());

        $response = $this->submit($user, $path, 'ip6-insert', ['ids' => 'n-1', 'mac' => 'AA-BB-CC-DD-EE-0F', 'ip6' => '2a02:61:0:ff:a8bb:ccff:fedd:ee0f', 'name' => 'alpha-eui']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id_nodes' => 1, 'mac' => 'aa:bb:cc:dd:ee:0f'], self::pick($this->addressAt('2a02:61:0:ff:a8bb:ccff:fedd:ee0f'), 'id_nodes', 'mac'));
    }

    /** PAR-IP6-01: an address of a device takes the device name; a posted name is ignored. */
    public function testOwnerCreatesADeviceAddress(): void
    {
        $response = $this->submit($this->loggedIn('testuser'), self::path('ip6', ['action' => 'insert', 'id_nodes' => 1]), 'ip6-insert',
            ['ids' => 'd-1', 'ip6' => '2a02:61:0:ee:0:ffff:a0c:1', 'name' => 'other'] + self::FLAGS);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['id_nodes' => null, 'id_devices' => 1, 'name' => 'alpha-r1', 'smokeping' => true],
            self::pick($this->addressAt('2a02:61:0:ee:0:ffff:a0c:1'), 'id_nodes', 'id_devices', 'name', 'smokeping'));
    }

    /** @return iterable<string, array{array<string, string>, string, string}> */
    public static function invalidInserts(): iterable
    {
        yield 'outside the node range' => [['ids' => 'n-1', 'ip6' => '2a02:61:3::1'], 'ip6', 'IPv6-Adresse (2a02:61:3::1 | 1) nicht erlaubt'];
        yield 'no address' => [['ids' => 'n-1', 'ip6' => '2a02:61:1::zz'], 'ip6', 'aria-invalid'];
        yield 'empty address' => [['ids' => 'n-1', 'ip6' => ''], 'ip6', 'aria-invalid'];
        yield 'duplicate' => [['ids' => 'n-1', 'ip6' => '2a02:61:1::1'], 'ip6', 'Diese IPv6-Adresse ist schon eingetragen.'];
        yield 'foreign node' => [['ids' => 'n-2', 'ip6' => '2a02:61:1::23'], 'ids', 'Bitte den Node oder ein Device dieses Nodes wählen.'];
        yield 'device of a foreign node' => [['ids' => 'd-2', 'ip6' => '2a02:61:1::23'], 'ids', 'Bitte den Node oder ein Device dieses Nodes wählen.'];
        yield 'v642 device' => [['ids' => 'd-4', 'ip6' => '2a02:61:1::23'], 'ids', 'Bitte den Node oder ein Device dieses Nodes wählen.'];
        yield 'no assignment' => [['ids' => '', 'ip6' => '2a02:61:1::23'], 'ids', 'Bitte den Node oder ein Device dieses Nodes wählen.'];
        yield 'no name' => [['ids' => 'n-1', 'ip6' => '2a02:61:1::23', 'name' => ''], 'name', 'aria-invalid'];
    }

    /**
     * PAR-IP6-01-neg, PAR-IP6-04: the server checks the address, its range for the node and the assignment; nothing is written.
     *
     * @param array<string, string> $fields
     */
    #[DataProvider('invalidInserts')]
    public function testInvalidInsertChangesNothing(array $fields, string $field, string $message): void
    {
        $before = $this->state();

        $response = $this->submit($this->loggedIn('testuser'), self::path('ip6', ['action' => 'insert', 'id_nodes' => 1]), 'ip6-insert', $fields + ['name' => 'x']);

        self::assertSame(422, $response->getStatusCode());
        $html = $response->getContent(false);
        self::assertMatchesRegularExpression('/id="f-'.$field.'"[^>]*aria-invalid="true"/', $html);
        self::assertStringContainsString($message, $html);
        self::assertSame($before, $this->state());
    }

    /** PAR-IP6-02: name, flags and assignment change; the address stays. */
    public function testOwnerChangesAnAddress(): void
    {
        $path = self::path('ip6', ['action' => 'update', 'id_nodes' => 1, 'id' => 1]);
        $user = $this->loggedIn('testuser');
        self::assertMatchesRegularExpression('/name="ip6" value="2a02:61:1::1" readonly/', $user->get($path)->getContent());

        $response = $this->submit($user, $path, 'ip6-update', ['ids' => 'n-1', 'ip6' => '2a02:61:1::1', 'name' => 'alpha-neu', 'smokeping' => 'on']);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Die IPv6-Adresse 2a02:61:1::1 wurde geändert.', $response->getContent());
        self::assertSame(['ip6' => '2a02:61:1::1', 'id_nodes' => 1, 'name' => 'alpha-neu', 'dns_forward' => false, 'smokeping' => true],
            self::pick($this->address(1), 'ip6', 'id_nodes', 'name', 'dns_forward', 'smokeping'));

        self::assertSame(200, $this->submit($user, $path, 'ip6-update', ['ids' => 'd-1', 'name' => 'x'])->getStatusCode());
        self::assertSame(['id_nodes' => null, 'id_devices' => 1, 'name' => 'alpha-r1'], self::pick($this->address(1), 'id_nodes', 'id_devices', 'name'));
    }

    /** PAR-IP6-02-neg (decision U-1): the address itself does not change. */
    public function testChangedAddressIsRejected(): void
    {
        $before = $this->state();

        $response = $this->submit($this->loggedIn('testuser'), self::path('ip6', ['action' => 'update', 'id_nodes' => 1, 'id' => 1]), 'ip6-update',
            ['ids' => 'n-1', 'ip6' => '2a02:61:1::2', 'name' => 'alpha-6']);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Die Adresse kann nicht geändert werden', $response->getContent(false));
        self::assertSame($before, $this->state());
    }

    /** PAR-IP6-02-neg: the derived v642 pair is changed only in section v642; other sections do not know it. */
    public function testV642PairIsNotAnIpv6Entry(): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $token = $user->tokenFrom(self::path('ip6', ['action' => 'update', 'id_nodes' => 1, 'id' => 1]), 'ip6-update');
        foreach ([4, 5] as $id) {
            foreach (['update', 'delete'] as $action) {
                $path = self::path('ip6', ['action' => $action, 'id_nodes' => 1, 'id' => $id]);
                self::assertSame(404, $user->get($path)->getStatusCode());
                self::assertSame(404, $user->post($path, ['_csrf_token' => $token, 'ids' => 'n-1', 'name' => 'x'])->getStatusCode());
            }
        }
        self::assertSame(404, $user->get(self::path('ip6', ['action' => 'update', 'id_nodes' => 1, 'id' => 999]))->getStatusCode());
        self::assertSame($before, $this->state());
    }

    /** PAR-IP6-03: delete after a confirmation page, with POST and CSRF. */
    public function testOwnerDeletesAnAddress(): void
    {
        $path = self::path('ip6', ['action' => 'delete', 'id_nodes' => 1, 'id' => 1]);
        $user = $this->loggedIn('testuser');
        $confirm = $user->get($path);
        self::assertSame(200, $confirm->getStatusCode());
        self::assertNotNull($this->address(1));

        $response = $this->submit($user, $path, 'ip6-delete', []);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Die IPv6-Adresse 2a02:61:1::1 wurde gelöscht.', $response->getContent());
        self::assertNull($this->address(1));
    }

    /** PAR-IP6-01 to PAR-IP6-03: the Tech-C of beta manages its addresses. */
    public function testTechContactManagesAddresses(): void
    {
        $tech = $this->loggedIn('testtech');
        self::assertSame(200, $this->submit($tech, self::path('ip6', ['action' => 'insert', 'id_nodes' => 2]), 'ip6-insert', ['ids' => 'd-2', 'ip6' => '2a02:61:2::5'] + self::FLAGS)->getStatusCode());
        self::assertSame(200, $this->submit($tech, self::path('ip6', ['action' => 'update', 'id_nodes' => 2, 'id' => 3]), 'ip6-update', ['ids' => 'n-2', 'name' => 'beta-neu'])->getStatusCode());
        self::assertSame('beta-neu', $this->address(3)['name'] ?? null);
        self::assertSame(200, $this->submit($tech, self::path('ip6', ['action' => 'delete', 'id_nodes' => 2, 'id' => 3]), 'ip6-delete', [])->getStatusCode());
        self::assertNull($this->address(3));
        self::assertSame(2, $this->addressAt('2a02:61:2::5')['id_devices'] ?? null);
    }

    /** PAR-IP6-01-neg to PAR-IP6-03-neg: a foreign member gets 403 for forms and posts; nothing changes. */
    public function testForeignMemberIsDenied(): void
    {
        $before = $this->state();
        foreach (['testfriend', 'testtech'] as $member) {
            $browser = $this->loggedIn($member);
            // testtech owns delta 4 and so has a valid token for each form.
            $own = self::path('ip6', ['action' => 'insert', 'id_nodes' => 'testtech' === $member ? 4 : 1]);
            foreach (['insert' => [], 'update' => ['id' => 1], 'delete' => ['id' => 1]] as $action => $id) {
                $path = self::path('ip6', ['action' => $action, 'id_nodes' => 1] + $id);
                self::assertSame(403, $browser->get($path)->getStatusCode(), $member.' '.$action);
                $token = 'testtech' === $member ? $browser->tokenFrom($own, 'ip6-insert') : 'x';
                self::assertSame(403, $browser->post($path, ['_csrf_token' => $token, 'ids' => 'n-1', 'ip6' => '2a02:61:1::30', 'name' => 'x'])->getStatusCode(), $member.' '.$action);
            }
        }
        self::assertSame($before, $this->state());
    }

    /** PAR-IP6-01-neg: a missing or forged CSRF token gives 403. */
    public function testCsrfIsRequired(): void
    {
        $before = $this->state();
        $user = $this->loggedIn('testuser');
        $path = self::path('ip6', ['action' => 'insert', 'id_nodes' => 1]);
        $fields = ['ids' => 'n-1', 'ip6' => '2a02:61:1::30', 'name' => 'x'];

        self::assertSame(403, $user->post($path, $fields)->getStatusCode());
        self::assertSame(403, $user->post($path, ['_csrf_token' => 'forged'] + $fields)->getStatusCode());
        self::assertSame(403, $this->submitWithTokenFrom($user, self::path('devices', ['action' => 'insert', 'id_nodes' => 1]), 'device-insert', $path, $fields)->getStatusCode());
        self::assertSame($before, $this->state());
    }
}
