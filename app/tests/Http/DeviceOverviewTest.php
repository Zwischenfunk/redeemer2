<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/** PAR-DEV-01, PAR-DEV-07, PAR-EXT-03: the device overview of a node, with the rights of each role. */
final class DeviceOverviewTest extends DeviceTestCase
{
    /** PAR-DEV-01, PAR-DEV-07, PAR-EXT-03 */
    public function testOwnerSeesDevicesAndAddressesOfTheNode(): void
    {
        $response = $this->loggedIn('testuser')->get(self::path('devices', ['id_nodes' => 1]));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->getHeaders()['cache-control'][0]);
        $html = $response->getContent();
        self::assertStringContainsString('Node: <strong>alpha</strong>', $html);

        $v4 = self::table($html, 'ipv4');
        self::assertSame(2, substr_count($v4, '<tr data-device-id='));
        self::assertStringNotContainsString('beta-r1', $v4);
        $main = self::tableRow($html, 'ipv4', 'device', 1);
        self::assertStringContainsString('data-kind="main"', $main);
        self::assertStringContainsString('href="/wien/?section=devices&amp;action=update&amp;id_nodes=1&amp;id=1"', $main);
        self::assertStringContainsString('title="NodeMasterIP"', $main);
        self::assertStringContainsString('<td>Test Antenna</td><td>Test Router A</td><td>test-ssid</td><td>02:00:00:00:00:01</td>', $main);
        self::assertStringContainsString('<a href="smokeping/?target=alpha.alpha-r1" target="smokeping">ja</a>', $main);
        self::assertStringContainsString('<a href="http://10.12.0.1/">10.12.0.1</a>', $main);
        self::assertStringContainsString('href="/wien/?section=devices&amp;action=delete&amp;id_nodes=1&amp;id=1"', $main);
        // testuser also manages gamma, so the device may move.
        self::assertStringContainsString('href="/wien/?section=devices&amp;action=move&amp;id_nodes=1&amp;id=1"', $main);

        $v642 = self::tableRow($html, 'ipv4', 'device', 4);
        self::assertStringContainsString('data-kind="v642"', $v642);
        self::assertStringContainsString('href="/wien/?section=v642&amp;action=update&amp;id_nodes=1&amp;id=4"', $v642);
        self::assertStringContainsString('<a href="/olsr2/smokeping/?target=alpha.alpha-v642__v4" target="smokeping">ja</a>', $v642);
        self::assertStringContainsString('<a href="http://185.194.20.1/">185.194.20.1</a>', $v642);
        self::assertStringContainsString('href="/wien/?section=v642&amp;action=delete&amp;id_nodes=1&amp;id=4"', $v642);
        self::assertStringNotContainsString('action=move', $v642);
        self::assertStringNotContainsString('NodeMasterIP', $v642);

        $v6 = self::table($html, 'ipv6');
        self::assertSame(4, substr_count($v6, '<tr data-ip6-id='));
        self::assertStringNotContainsString('beta-6', $v6);
        $node = self::tableRow($html, 'ipv6', 'ip6', 1);
        self::assertStringContainsString('<td>(alpha)</td>', $node);
        self::assertStringContainsString('href="/wien/?section=ip6&amp;action=update&amp;id_nodes=1&amp;id=1"', $node);
        self::assertStringContainsString('<a href="/olsr2/smokeping/?target=alpha.alpha-6" target="smokeping">ja</a>', $node);
        self::assertStringContainsString('<a href="http://[2a02:61:1::1]/">2a02:61:1::1</a>', $node);
        self::assertStringContainsString('href="/wien/?section=ip6&amp;action=delete&amp;id_nodes=1&amp;id=1"', $node);
        // Only addresses from 2a02:61:0: may move; the user block of the node stays.
        self::assertStringNotContainsString('action=move6', $node);
        $eui64 = self::tableRow($html, 'ipv6', 'ip6', 2);
        self::assertStringContainsString('<td>alpha-r1</td>', $eui64);
        self::assertStringContainsString('<input type="checkbox" disabled checked aria-label="AAAA"><input type="checkbox" disabled aria-label="PTR">', $eui64);
        self::assertStringContainsString('<td>nein</td>', $eui64);
        self::assertStringContainsString('href="/wien/?section=devices&amp;action=move6&amp;id_nodes=1&amp;id=2"', $eui64);
        $pair = self::tableRow($html, 'ipv6', 'ip6', 5);
        self::assertStringContainsString('data-kind="v642"', $pair);
        self::assertStringContainsString('href="/wien/?section=v642&amp;action=update&amp;id_nodes=1&amp;id=4"', $pair);
        self::assertStringContainsString('<a href="/olsr2/smokeping/?target=alpha.alpha-v642" target="smokeping">ja</a>', $pair);
        self::assertStringNotContainsString('action=delete', $pair);

        self::assertStringContainsString('href="/wien/?section=devices&amp;action=insert&amp;id_nodes=1"', $html);
        self::assertStringContainsString('href="/wien/?section=ip6&amp;action=insert&amp;id_nodes=1"', $html);
        // The node already has its one v642 device.
        self::assertStringNotContainsString('section=v642&amp;action=insert', $html);
    }

    /** PAR-DEV-01 */
    public function testTechContactSeesTheNodeAndMayAddAV642Device(): void
    {
        $html = $this->loggedIn('testtech')->get(self::path('devices', ['id_nodes' => 2]))->getContent();

        self::assertStringContainsString('beta-r1', self::tableRow($html, 'ipv4', 'device', 2));
        self::assertStringContainsString('beta-6', self::tableRow($html, 'ipv6', 'ip6', 3));
        self::assertStringContainsString('<a href="smokeping/?target=beta.beta-r1" target="smokeping">ja</a>', self::tableRow($html, 'ipv4', 'device', 2));
        self::assertStringContainsString('href="/wien/?section=v642&amp;action=insert&amp;id_nodes=2"', $html);
    }

    /** PAR-DEV-01: the old section names of the IPv6 and v642 pages show the same overview. */
    public function testIpv6AndV642SectionsShowTheSameOverview(): void
    {
        $user = $this->loggedIn('testuser');
        foreach (['ip6', 'v642'] as $section) {
            $html = $user->get(self::path($section, ['id_nodes' => 1]))->getContent();
            self::assertStringContainsString('alpha-r1', self::tableRow($html, 'ipv4', 'device', 1));
        }
    }

    /** PAR-DEV-01-neg */
    public function testForeignMemberMayNotSeeTheNode(): void
    {
        $friend = $this->loggedIn('testfriend');
        foreach (['devices', 'ip6', 'v642'] as $section) {
            self::assertSame(403, $friend->get(self::path($section, ['id_nodes' => 1]))->getStatusCode());
        }
        // testtech is Tech-C of beta, not of alpha.
        self::assertSame(403, $this->loggedIn('testtech')->get(self::path('devices', ['id_nodes' => 1]))->getStatusCode());
    }

    /** @return iterable<string, array{array<string, string>, int}> */
    public static function badNodes(): iterable
    {
        yield 'unknown node' => [['id_nodes' => '999'], 404];
        yield 'proposal row' => [['id_nodes' => '-1'], 404];
        yield 'no node' => [[], 404];
        yield 'not a number' => [['id_nodes' => 'x'], 404];
        yield 'unknown action' => [['id_nodes' => '1', 'action' => 'nope'], 404];
    }

    /** @param array<string, string> $query */
    #[DataProvider('badNodes')]
    public function testUnknownNodeOrActionIsNotFound(array $query, int $status): void
    {
        self::assertSame($status, $this->loggedIn('testuser')->get(self::path('devices', $query))->getStatusCode());
    }

    public function testOverviewIsReadOnly(): void
    {
        $user = $this->loggedIn('testuser');
        self::assertSame(405, $user->post(self::path('devices', ['id_nodes' => 1]))->getStatusCode());
        // Without a login the page is the login form.
        self::assertStringContainsString('name="CSRFtoken"', (new Browser())->get(self::path('devices', ['id_nodes' => 1]))->getContent());
    }

    /** PAR-DEV-01: a member with only one node has no move links. */
    public function testNoMoveLinksWithOnlyOneManagedNode(): void
    {
        $db = $this->db();
        $node = (int) $db->fetchOne("SELECT insertnode(8, 'single9', NULL, NULL, NULL, NULL, NULL, NULL, 'f')");
        $db->fetchOne("SELECT insertdevice(?, 'only', NULL, NULL, NULL, NULL, 't')", [$node]);
        $db->fetchOne("SELECT insertip6('n', ?, '2a02:61:0:ff::8', 'only6', 't', 't', 't', NULL, NULL, NULL, NULL)", [$node]);

        $html = $this->loggedIn('testfriend')->get(self::path('devices', ['id_nodes' => $node]))->getContent();
        self::assertStringContainsString('only', self::table($html, 'ipv4'));
        self::assertStringContainsString('only6', self::table($html, 'ipv6'));
        self::assertStringNotContainsString('action=move', $html);
    }
}
