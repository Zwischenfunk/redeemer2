<?php

namespace App\Tests\Http;

/**
 * PAR-MAIL-05: every page that shows an e-mail address carries the same status fragment and loads the script once.
 */
final class MailboxStatusPagesTest extends HttpStackTestCase
{
    private const SCRIPT = '<script src="/wien/assets/mailbox-status.js" defer></script>';
    private const SEARCH = '/?section=member&action=search';

    /** @return list<array<string, string>> the data attributes of every status fragment, in page order */
    private function fragments(string $html): array
    {
        preg_match_all('/<span data-mail-status ([^>]*)>/', $html, $spans);
        $found = [];
        foreach ($spans[1] as $attributes) {
            preg_match_all('/([\w-]+)="([^"]*)"/', $attributes, $pairs, PREG_SET_ORDER);
            $found[] = array_map(html_entity_decode(...), array_column($pairs, 2, 1)); // names the attribute values
        }

        return $found;
    }

    /** @param array<string, string> $fragment */
    private function assertWired(array $fragment, string $id, string $address): void
    {
        self::assertSame($id, $fragment['data-member-id']);
        self::assertSame($address, $fragment['data-address']);
        self::assertSame('/wien/mailbox-status', $fragment['data-url']);
        self::assertNotSame('', $fragment['data-token']);
        self::assertSame('status', $fragment['role']);
        self::assertSame('polite', $fragment['aria-live']);
    }

    private function search(Browser $browser, string $term): string
    {
        $token = $browser->tokenFrom(self::SEARCH, 'member-search');
        self::assertSame(301, $browser->post(self::SEARCH, ['search' => $term, 'limitresult' => '1', '_csrf_token' => $token])->getStatusCode());

        return $browser->get(self::SEARCH)->getContent();
    }

    public function testHomePageShowsTheStatusOfTheOwnAddress(): void
    {
        $html = $this->loggedIn('testuser')->get('/')->getContent();

        $fragments = $this->fragments($html);
        self::assertCount(1, $fragments);
        $this->assertWired($fragments[0], '3', 'testuser@example.test');
        self::assertArrayNotHasKey('data-input', $fragments[0]);
        self::assertSame(1, substr_count($html, self::SCRIPT));
    }

    public function testHomePageEscapesAnAddressWithMarkup(): void
    {
        $this->db()->executeStatement('UPDATE members SET email = ? WHERE id = 3', ['a"b<c>@example.test']);
        $html = $this->loggedIn('testuser')->get('/')->getContent();

        self::assertSame('a"b<c>@example.test', $this->fragments($html)[0]['data-address']);
        self::assertStringNotContainsString('<c>', $html);
    }

    public function testProfileFormShowsTheStatusNextToTheEmailInput(): void
    {
        $html = $this->loggedIn('testuser')->get('/?section=member&action=update')->getContent();

        $fragments = $this->fragments($html);
        self::assertCount(1, $fragments);
        $this->assertWired($fragments[0], '3', 'testuser@example.test');
        self::assertSame('f-email', $fragments[0]['data-input']);
        self::assertMatchesRegularExpression('/<input id="f-email" name="email" value="testuser@example.test"[^>]*>\s*<span data-mail-status /', $html);
        self::assertSame(1, substr_count($html, self::SCRIPT));
    }

    public function testProfileFormOfAnotherMemberShowsThatMembersAddress(): void
    {
        $html = $this->loggedIn('testadmin')->get('/?section=member&action=update&id=4')->getContent();

        $fragments = $this->fragments($html);
        self::assertCount(1, $fragments);
        $this->assertWired($fragments[0], '4', 'testowner2@example.test');
        self::assertSame('f-email', $fragments[0]['data-input']);
        self::assertSame(1, substr_count($html, self::SCRIPT));
    }

    public function testInsertFormShowsAnEmptyStatusForTheTypedAddress(): void
    {
        $html = $this->loggedIn('testadmin')->get('/?section=member&action=insert')->getContent();

        $fragments = $this->fragments($html);
        self::assertCount(1, $fragments);
        $this->assertWired($fragments[0], '', '');
        self::assertSame('f-email', $fragments[0]['data-input']);
        self::assertMatchesRegularExpression('/<input id="f-email" name="email" value=""\s*>/', $html);
        self::assertSame(1, substr_count($html, self::SCRIPT));
    }

    public function testSearchRowsEachCarryTheirOwnStatusAndTheScriptLoadsOnce(): void
    {
        $html = $this->search($this->loggedIn('testadmin'), 'test');

        preg_match_all('/<tr data-member-id="(\d+)"/', $html, $rows);
        $fragments = $this->fragments($html);
        self::assertGreaterThan(3, count($rows[1]));
        self::assertCount(count($rows[1]), $fragments);
        foreach ($fragments as $position => $fragment) {
            $id = $rows[1][$position];
            $this->assertWired($fragment, $id, $this->db()->fetchOne('SELECT email FROM members WHERE id = ?', [(int) $id]));
            self::assertArrayNotHasKey('data-input', $fragment);
        }
        self::assertSame(1, substr_count($html, self::SCRIPT));
    }

    public function testSearchWithoutHitsDoesNotLoadTheScript(): void
    {
        $html = $this->search($this->loggedIn('testadmin'), 'no-such-member');

        self::assertSame([], $this->fragments($html));
        self::assertStringNotContainsString('mailbox-status.js', $html);
    }

    public function testPagesWithoutAddressesDoNotLoadTheScript(): void
    {
        $browser = $this->loggedIn('testuser');

        foreach (['/ueber', '/?section=nodes'] as $path) {
            self::assertStringNotContainsString('mailbox-status', $browser->get($path)->getContent(), $path);
        }
    }

    public function testScriptAndStatesAreServedByNginx(): void
    {
        $browser = $this->loggedIn('testuser');

        $script = $browser->get('/assets/mailbox-status.js');
        self::assertSame(200, $script->getStatusCode());
        self::assertStringContainsString('javascript', $script->getHeaders()['content-type'][0]);
        self::assertStringContainsString('[data-mail-status]', $script->getContent());

        $styles = $browser->get('/assets/redeemer.css')->getContent();
        foreach (['ok', 'warn', 'error', 'pending', 'neutral'] as $state) {
            self::assertStringContainsString('.mail-status-'.$state.' {', $styles);
        }
    }
}
