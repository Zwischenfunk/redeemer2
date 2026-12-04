<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/** PAR-NAV-01 to -06 and -08, PAR-EXT-01, -02, -05, PAR-MEM-10: the menu, the admin bar and the footer. */
final class NavigationTest extends HttpStackTestCase
{
    /** @return iterable<string, array{string, string, string}> menu label, link target, a text of the target page */
    public static function menuEntries(): iterable
    {
        yield 'Hauptseite' => ['Hauptseite', '/wien/', 'Willkommen im Redeemer'];
        yield 'Benutzerdaten' => ['Benutzerdaten', '/wien/?section=member&amp;action=update', 'data-form="member-update"'];
        yield 'Nodes' => ['Nodes', '/wien/?section=nodes', 'alpha'];
    }

    /** PAR-NAV-01 to -03: each internal menu entry links to its legacy URL, and the page opens. */
    #[DataProvider('menuEntries')]
    public function testMenuEntryOpensItsPage(string $label, string $href, string $text): void
    {
        $member = $this->loggedIn('testuser');

        self::assertStringContainsString('<a href="'.$href.'">'.$label.'</a>', $member->get('/')->getContent());
        $page = $member->get(substr(html_entity_decode($href), strlen('/wien')));
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString($text, $page->getContent());
    }

    /** PAR-NAV-04, PAR-EXT-01, PAR-EXT-02: VoIP and Phonebook stay external links with unchanged targets. */
    public function testVoipAndPhonebookAreUnchangedExternalLinks(): void
    {
        $home = $this->loggedIn('testuser')->get('/')->getContent();

        self::assertStringContainsString('<a href="https://voip.funkfeuer.at/extensions/">VoIP</a>', $home);
        self::assertStringContainsString('<a href="https://voip.funkfeuer.at/phonebook/">Phonebook</a>', $home);
    }

    /** PAR-NAV-05, A-1: the menu logs out with a POST form and a token instead of the GET link. */
    public function testLogoutIsAPostFormInTheMenu(): void
    {
        $member = $this->loggedIn('testuser');
        $home = $member->get('/')->getContent();

        self::assertMatchesRegularExpression('#<form method="post" action="/wien/\?logoff=true" data-form="logout">#', $home);
        self::assertSame(303, $member->post('/?logoff=true', ['_csrf_token' => Browser::token($home, 'logout')])->getStatusCode());
        self::assertStringContainsString('name="CSRFtoken"', $member->get('/')->getContent());
    }

    /** PAR-NAV-01 to -05: an anonymous visitor sees only Hauptseite and Über. */
    public function testAnonymousVisitorSeesNoMemberMenu(): void
    {
        $page = (new Browser())->get('/')->getContent();

        self::assertStringContainsString('>Hauptseite</a>', $page);
        self::assertStringNotContainsString('>Benutzerdaten</a>', $page);
        self::assertStringNotContainsString('voip.funkfeuer.at', $page);
        self::assertStringNotContainsString('data-form="logout"', $page);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function roles(): iterable
    {
        yield 'admin' => ['testadmin', 'Admin'];
        yield 'superuser' => ['testsuper', 'Superuser'];
        yield 'member' => ['testuser', null];
        yield 'honorary member' => ['testhonor', null];
    }

    /** PAR-NAV-06: only admins and superusers see the bar with create, search and the User-ID form. */
    #[DataProvider('roles')]
    public function testAdminBarOnlyForAdminAndSuperuser(string $nickname, ?string $role): void
    {
        $home = $this->loggedIn($nickname)->get('/')->getContent();

        if (null === $role) {
            self::assertStringNotContainsString('Mitgliederverwaltung', $home);
            self::assertStringNotContainsString('data-form="member-search"', $home);
            self::assertStringNotContainsString('data-form="member-goto"', $home);

            return;
        }
        self::assertStringContainsString('<strong>Mitgliederverwaltung: '.$role.'</strong>', $home);
        self::assertStringContainsString('<a href="/wien/?section=member&amp;action=insert">Benutzer anlegen</a>', $home);
        self::assertStringContainsString('<a href="/wien/?section=member&amp;action=search">Mitglieder suchen</a>', $home);
        self::assertStringContainsString('data-form="member-search"', $home);
        self::assertMatchesRegularExpression('#<form method="get" action="/wien/" data-form="member-goto">.*name="section" value="member".*name="action" value="update".*name="id".*User-ID ändern#s', $home);
    }

    /** PAR-MEM-10: the User-ID form jumps to the profile of the id; a member gets 403 for a foreign id. */
    public function testUserIdFormOpensTheProfileOfTheId(): void
    {
        foreach (['testadmin', 'testsuper'] as $nickname) {
            $profile = $this->loggedIn($nickname)->get('/?section=member&action=update&id=4');
            self::assertSame(200, $profile->getStatusCode(), $nickname);
            self::assertStringContainsString('testowner2@example.test', $profile->getContent(), $nickname);
        }
        self::assertSame(403, $this->loggedIn('testuser')->get('/?section=member&action=update&id=4')->getStatusCode());
    }

    /** PAR-NAV-08: the footer names the address family of the client; the test client connects over IPv4. */
    public function testFooterShowsTheAddressFamily(): void
    {
        self::assertStringContainsString('<footer>Verbindung: IPv4</footer>', $this->loggedIn('testuser')->get('/')->getContent());
        self::assertStringNotContainsString('<footer>', (new Browser())->get('/')->getContent());
    }

    /** PAR-EXT-05: the header replaces the logo and icons of portal.funkfeuer.at on purpose; no page loads external images. */
    public function testHeaderLoadsNoExternalImages(): void
    {
        foreach (['/', '/?section=nodes', '/?section=member&action=update'] as $path) {
            $page = $this->loggedIn('testuser')->get($path)->getContent();
            self::assertStringContainsString('<a class="brand" href="/wien/">Redeemer</a>', $page);
            self::assertStringNotContainsString('portal.funkfeuer.at', $page);
            self::assertDoesNotMatchRegularExpression('#<(?:img|link|script)[^>]+(?:src|href)="(?:https?:)?//#', $page);
        }
    }
}
