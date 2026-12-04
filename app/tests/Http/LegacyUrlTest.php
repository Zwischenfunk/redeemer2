<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A-6: the rewrite keeps a selected set of legacy read URLs; every other legacy URL gives 404. The test pins both
 * lists for a logged-in member (testuser 3, owner of alpha 1) and for an anonymous visitor.
 */
final class LegacyUrlTest extends HttpStackTestCase
{
    /** @return iterable<string, array{string, string}> legacy read URL and a text the page shows */
    public static function readableUrls(): iterable
    {
        yield 'home' => ['/', 'Willkommen im Redeemer'];
        yield 'home through index.php' => ['/index.php', 'Willkommen im Redeemer'];
        yield 'profile' => ['/?section=member&action=update', 'testuser@example.test'];
        yield 'profile through index.php' => ['/index.php?section=member&action=update', 'testuser@example.test'];
        yield 'own profile by id' => ['/?section=member&action=update&id=3', 'testuser@example.test'];
        yield 'node overview' => ['/?section=nodes', 'alpha'];
        yield 'node overview through index.php' => ['/index.php?section=nodes', 'alpha'];
        yield 'own node overview by id_members' => ['/?section=nodes&id_members=3', 'alpha'];
        yield 'node update form' => ['/?section=nodes&action=update&id=1', 'data-form="node-update"'];
        yield 'node insert form' => ['/?section=nodes&action=insert', 'data-form="node-insert"'];
        yield 'device overview' => ['/?section=devices&id_nodes=1', 'alpha-r1'];
        yield 'IPv6 overview' => ['/?section=ip6&id_nodes=1', 'alpha-6'];
        yield 'v642 overview' => ['/?section=v642&id_nodes=1', 'alpha-v642'];
        yield 'device update form' => ['/?section=devices&action=update&id_nodes=1&id=1', 'data-form="device-update"'];
        yield 'IPv6 update form' => ['/?section=ip6&action=update&id_nodes=1&id=1', 'data-form="ip6-update"'];
        yield 'v642 update form' => ['/?section=v642&action=update&id_nodes=1&id=4', 'data-form="v642-update"'];
        yield 'about' => ['/ueber', 'Über diesen Stand'];
    }

    /** PAR-NAV-01 to -03, PAR-NODE-01, PAR-DEV-01, A-6: the kept read URLs still open for a member. */
    #[DataProvider('readableUrls')]
    public function testKeptLegacyReadUrlOpens(string $url, string $text): void
    {
        $response = $this->loggedIn('testuser')->get($url);

        self::assertSame(200, $response->getStatusCode(), $url);
        self::assertStringContainsString($text, $response->getContent(), $url);
    }

    /** @return iterable<string, array{string}> legacy URLs the rewrite does not map */
    public static function goneUrls(): iterable
    {
        yield 'internal VoIP (EXCL-01)' => ['/?section=voip'];
        yield 'internal VoIP SIP (EXCL-01)' => ['/?section=voip_sip&action=insert'];
        yield 'internal meetme (EXCL-01)' => ['/?section=meetme'];
        yield 'internal phonebook (EXCL-02)' => ['/?section=phonebook'];
        yield 'unknown section' => ['/?section=stats'];
        yield 'unknown member action' => ['/?section=member&action=askDelete&id=9'];
        yield 'unknown node action' => ['/?section=nodes&action=askResign&id=2'];
        yield 'unknown device action' => ['/?section=devices&action=askDelete&id=1'];
        yield 'password reset while logged in' => ['/?section=pwdreset'];
        yield 'mailbox check script' => ['/verifymail.php?m=testuser@example.test&id=x'];
        yield 'reminder script (EXCL-03)' => ['/sendactivatemail.php'];
        yield 'path below index.php' => ['/index.php/member'];
    }

    /** A-6, A-8, PAR-EXCL-01 to -03: other legacy URLs give 404 and change nothing. */
    #[DataProvider('goneUrls')]
    public function testOtherLegacyUrlIsNotFound(string $url): void
    {
        $member = $this->loggedIn('testuser');

        self::assertSame(404, $member->get($url)->getStatusCode(), $url);
    }

    /** A-6: the anonymous visitor reaches the login page through the legacy entry and the reset form. */
    public function testAnonymousLegacyEntryShowsLoginAndReset(): void
    {
        $anonymous = new Browser();

        self::assertStringContainsString('name="CSRFtoken"', $anonymous->get('/index.php')->getContent());
        self::assertStringContainsString('name="password"', $anonymous->get('/index.php?section=nodes')->getContent());
        self::assertStringContainsString('data-form="password-reset"', $anonymous->get('/?section=pwdreset')->getContent());
        self::assertSame(404, $anonymous->get('/verifymail.php')->getStatusCode());
    }
}
