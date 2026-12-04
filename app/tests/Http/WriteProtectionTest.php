<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A-1 across all sections: a legacy GET-W link only shows a confirmation or a form, every write needs POST with a
 * valid CSRF token, and a direct URL of a foreign object is denied. Each test compares the whole database state and
 * the LDAP accounts before and after the requests.
 */
final class WriteProtectionTest extends HttpStackTestCase
{
    /** Every table a write of the member pages can change, with all columns. */
    private const STATE = <<<'SQL'
        SELECT (SELECT json_agg(t ORDER BY id) FROM members t)::text
            || (SELECT json_agg(t ORDER BY id_roles, id_members) FROM members_roles t)::text
            || (SELECT json_agg(t ORDER BY id) FROM nodes t)::text
            || (SELECT json_agg(t ORDER BY id) FROM devices t)::text
            || (SELECT json_agg(t ORDER BY id) FROM ips t)::text
            || (SELECT json_agg(t ORDER BY id) FROM ip6 t)::text
            || COALESCE((SELECT json_agg(t ORDER BY hash) FROM verify t)::text, '[]')
        SQL;

    /** The placeholder for the id of a member that the test creates and that the admin may delete. */
    private const NEW_MEMBER = '{new}';

    /** The placeholder for the id of a v642 device that the test creates on a node of testtech. */
    private const FOREIGN_V642 = '{v642}';

    /** Returns the database rows and the LDAP accounts as one comparable string. */
    private function state(): string
    {
        $accounts = [];
        foreach ($this->bindAsService()->query($this->baseDn(), '(objectClass=posixAccount)')->execute() as $entry) {
            $attributes = $entry->getAttributes();
            ksort($attributes);
            $accounts[$entry->getDn()] = $attributes;
        }
        ksort($accounts);

        return $this->db()->fetchOne(self::STATE).json_encode($accounts, JSON_THROW_ON_ERROR);
    }

    /** Creates a member without roles and nodes, so that only the missing confirmation keeps it. */
    private function deletableMember(): int
    {
        self::assertSame(200, $this->createMember($this->loggedIn('testadmin'), $this->newMember())->getStatusCode());

        return (int) $this->db()->fetchOne("SELECT id FROM members WHERE nickname = 'newbie'");
    }

    /** @return iterable<string, array{?string, string, string}> actor (null = anonymous), legacy URL, form on the page */
    public static function legacyGetWrites(): iterable
    {
        yield 'member delete' => ['testadmin', '/?section=member&action=delete&id='.self::NEW_MEMBER, 'member-delete'];
        yield 'member delete with do' => ['testadmin', '/?section=member&action=delete&id='.self::NEW_MEMBER.'&do=true', 'member-delete'];
        yield 'member insert' => ['testadmin', '/?section=member&action=insert&do=true&nickname=getwrite&firstname=Get&lastname=Write&email=getwrite@example.test', 'member-create'];
        yield 'member update' => ['testuser', '/?section=member&action=update&do=true&telephone=0815&email=changed@example.test', 'member-update'];
        yield 'member transform' => ['testadmin', '/?section=member&action=update&id=3&transform=go', 'member-transform'];
        yield 'node delete' => ['testtech', '/?section=nodes&action=delete&id=4', 'node-delete'];
        yield 'node resign' => ['testtech', '/?section=nodes&action=resign&id=2', 'node-resign'];
        yield 'node resign with p (owner withdraws)' => ['testuser', '/?section=nodes&action=resign&id=1&p=6', 'node-withdraw'];
        yield 'node withdraw' => ['testuser', '/?section=nodes&action=withdraw&id=1', 'node-withdraw'];
        yield 'node accept Tech-C' => ['testplain', '/?section=nodes&action=accept&id=1', 'node-accept'];
        yield 'node decline Tech-C' => ['testplain', '/?section=nodes&action=decline&id=1', 'node-decline'];
        yield 'node decline with p (owner withdraws)' => ['testuser', '/?section=nodes&action=decline&id=1&p=6', 'node-withdraw'];
        yield 'node accept owner' => ['testhonor', '/?section=nodes&action=accept&id=2', 'node-accept'];
        yield 'node insert' => ['testuser', '/?section=nodes&action=insert&do=true&name=getwrite', 'node-insert'];
        yield 'node update' => ['testuser', '/?section=nodes&action=update&id=1&do=true&name=renamed', 'node-update'];
        yield 'node propose owner' => ['testuser', '/?section=nodes&action=proposeOwner&id=3&do=true&recipient_type=id&id_tech_c=8', 'node-propose'];
        yield 'device delete' => ['testuser', '/?section=devices&action=delete&id=1', 'device-delete'];
        yield 'device delete with node' => ['testuser', '/?section=devices&action=delete&id_nodes=1&id=1&do=true', 'device-delete'];
        yield 'device insert' => ['testuser', '/?section=devices&action=insert&id_nodes=1&do=true&name=getwrite', 'device-insert'];
        yield 'device update' => ['testuser', '/?section=devices&action=update&id=1&do=true&name=renamed', 'device-update'];
        yield 'device move' => ['testuser', '/?section=devices&action=move&id=1&do=true&id_nodes=3', 'device-move'];
        yield 'IPv6 move' => ['testuser', '/?section=devices&action=move6&id=2&do=true&id_nodes=3', 'ip6-move'];
        yield 'IPv6 delete node address' => ['testuser', '/?section=ip6&action=delete&id=1', 'ip6-delete'];
        yield 'IPv6 delete EUI-64 address' => ['testuser', '/?section=ip6&action=delete&id=2', 'ip6-delete'];
        yield 'IPv6 insert' => ['testuser', '/?section=ip6&action=insert&id_nodes=1&do=true&ids=n-1&ip6=2a02:61:1::22', 'ip6-insert'];
        yield 'v642 delete' => ['testuser', '/?section=v642&action=delete&id=4', 'v642-delete'];
        yield 'v642 insert' => ['testuser', '/?section=v642&action=insert&id_nodes=3&do=true&name=getwrite&id_ips=201', 'v642-insert'];
        yield 'password reset' => [null, '/?section=pwdreset&action=reset&nickname=testuser&email=testuser@example.test', 'password-reset'];
    }

    /** PAR-MEM-11, PAR-NODE-08, -12, -13, -14, PAR-DEV-04, PAR-IP6-03, PAR-V642-04, A-1: a legacy link writes nothing. */
    #[DataProvider('legacyGetWrites')]
    public function testLegacyGetWriteOnlyShowsAConfirmation(?string $actor, string $url, string $form): void
    {
        if (str_contains($url, self::NEW_MEMBER)) {
            $url = str_replace(self::NEW_MEMBER, (string) $this->deletableMember(), $url);
        }
        $browser = null === $actor ? new Browser() : $this->loggedIn($actor);
        $this->mailpit('DELETE', '/api/v1/messages');
        $before = $this->state();

        $response = $browser->get($url);

        self::assertSame(200, $response->getStatusCode(), $url);
        self::assertStringContainsString('data-form="'.$form.'"', $response->getContent(), $url);
        self::assertSame($before, $this->state(), $url);
        self::assertSame([], $this->messages(), $url);
        self::assertStringNotContainsString('name="password"', null === $actor ? '' : $browser->get('/')->getContent());
    }

    /** PAR-AUTH-07, A-1: the legacy logout link and a GET of the mailbox check do nothing. */
    public function testLegacyGetOfPostOnlyEndpointsIsRejected(): void
    {
        $user = $this->loggedIn('testuser');
        $before = $this->state();

        self::assertSame(405, $user->get('/?logoff=true')->getStatusCode());
        self::assertSame(405, $user->get('/mailbox-status?m=testuser@example.test')->getStatusCode());
        self::assertStringContainsString('testuser@example.test', $user->get('/')->getContent());
        self::assertSame($before, $this->state());
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}> actor, write URL and a valid form, so
     *                                                                         that only the token can stop the write
     */
    public static function writes(): iterable
    {
        yield 'logout' => ['testuser', '/?logoff=true', []];
        yield 'mailbox check' => ['testuser', '/mailbox-status', ['m' => 'testuser@example.test', 'id' => '3']];
        yield 'member update' => ['testuser', '/?section=member&action=update', ['telephone' => '0815', 'email' => 'testuser@example.test']];
        yield 'member insert' => ['testadmin', '/?section=member&action=insert', ['nickname' => 'forged', 'firstname' => 'Fo', 'lastname' => 'Rged', 'street' => 'Weg', 'housenumber' => '1', 'zip' => '1010', 'town' => 'Wien', 'email' => 'forged@example.test']];
        yield 'member delete' => ['testadmin', '/?section=member&action=delete&id='.self::NEW_MEMBER, []];
        yield 'member transform' => ['testadmin', '/?section=member&action=update&id=3', ['transform' => 'go']];
        yield 'member search' => ['testadmin', '/?section=member&action=search', ['search' => 'testuser']];
        yield 'node insert' => ['testuser', '/?section=nodes&action=insert', ['name' => 'forged', 'map' => 'on']];
        yield 'node update' => ['testuser', '/?section=nodes&action=update&id=1', ['name' => 'forged']];
        yield 'node delete' => ['testtech', '/?section=nodes&action=delete&id=4', []];
        yield 'node resign' => ['testtech', '/?section=nodes&action=resign&id=2', []];
        yield 'node withdraw' => ['testuser', '/?section=nodes&action=withdraw&id=1', ['proposal' => '-1']];
        yield 'node accept' => ['testplain', '/?section=nodes&action=accept&id=1', ['proposal' => '-1']];
        yield 'node decline' => ['testplain', '/?section=nodes&action=decline&id=1', ['proposal' => '-1']];
        yield 'node propose owner' => ['testuser', '/?section=nodes&action=proposeOwner&id=3', ['recipient_type' => 'id', 'id_tech_c' => '8']];
        yield 'node propose Tech-C' => ['testuser', '/?section=nodes&action=proposeTechC&id=3', ['recipient_type' => 'id', 'id_tech_c' => '8']];
        yield 'device insert' => ['testuser', '/?section=devices&action=insert&id_nodes=1', ['name' => 'forged']];
        yield 'device update' => ['testuser', '/?section=devices&action=update&id=1', ['name' => 'forged']];
        yield 'device delete' => ['testuser', '/?section=devices&action=delete&id=1', []];
        yield 'device move' => ['testuser', '/?section=devices&action=move&id=1', ['id_nodes' => '3']];
        yield 'IPv6 move' => ['testuser', '/?section=devices&action=move6&id=2', ['id_nodes' => '3']];
        yield 'IPv6 insert' => ['testuser', '/?section=ip6&action=insert&id_nodes=1', ['ids' => 'n-1', 'ip6' => '2a02:61:1::22', 'name' => 'forged']];
        yield 'IPv6 update' => ['testuser', '/?section=ip6&action=update&id=1', ['ids' => 'n-1', 'ip6' => '2a02:61:1::23', 'name' => 'forged']];
        yield 'IPv6 delete' => ['testuser', '/?section=ip6&action=delete&id=1', []];
        yield 'v642 insert' => ['testuser', '/?section=v642&action=insert&id_nodes=3', ['name' => 'forged', 'id_ips' => '201']];
        yield 'v642 update' => ['testuser', '/?section=v642&action=update&id=4', ['name' => 'forged', 'id_ips' => '201']];
        yield 'v642 delete' => ['testuser', '/?section=v642&action=delete&id=4', []];
    }

    /**
     * A-1, PAR-*-neg: every write of a logged-in member is refused without a token and with a forged token. The login
     * (PAR-AUTH-04, -05) and the password reset (PAR-AUTH-10) have their own CSRF tests.
     *
     * @param array<string, string> $fields
     */
    #[DataProvider('writes')]
    public function testEveryWriteNeedsAValidToken(string $actor, string $url, array $fields): void
    {
        if (str_contains($url, self::NEW_MEMBER)) {
            $url = str_replace(self::NEW_MEMBER, (string) $this->deletableMember(), $url);
        }
        $browser = $this->loggedIn($actor);
        $this->mailpit('DELETE', '/api/v1/messages');
        $before = $this->state();

        self::assertSame(403, $browser->post($url, $fields)->getStatusCode(), $url.' without token');
        self::assertSame(403, $browser->post($url, $fields + ['_csrf_token' => 'forged'])->getStatusCode(), $url.' with forged token');

        self::assertSame($before, $this->state(), $url);
        self::assertSame([], $this->messages(), $url);
        self::assertStringContainsString($actor.'@example.test', $browser->get('/')->getContent(), 'still logged in as '.$actor);
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: ?string, 3: ?string, 4?: int}> actor, URL of an object
     *         the actor has no right to, page of an object the actor may change with the same action (null: the
     *         URL has no write action), form on that page whose token the POST carries, status of the POST (overviews
     *         only read, so they refuse POST with 405)
     */
    public static function foreignObjects(): iterable
    {
        yield 'foreign profile' => ['testuser', '/?section=member&action=update&id=4', '/?section=member&action=update', 'member-update'];
        // A member gets no delete, create or transform form, so no token of these forms exists in the session: the POST
        // carries the token of the own profile form, and the 403 does not show which check refused it.
        yield 'member delete as member' => ['testuser', '/?section=member&action=delete&id=9', '/?section=member&action=update', 'member-update'];
        yield 'member insert as member' => ['testuser', '/?section=member&action=insert', '/?section=member&action=update', 'member-update'];
        yield 'transform as member' => ['testuser', '/?section=member&action=update&id=4', '/?section=member&action=update', 'member-update'];
        yield 'foreign node update' => ['testtech', '/?section=nodes&action=update&id=1', '/?section=nodes&action=update&id=4', 'node-update'];
        yield 'foreign node delete' => ['testtech', '/?section=nodes&action=delete&id=1', '/?section=nodes&action=delete&id=4', 'node-delete'];
        yield 'foreign node resign' => ['testtech', '/?section=nodes&action=resign&id=3', '/?section=nodes&action=resign&id=2', 'node-resign'];
        yield 'foreign node withdraw' => ['testuser', '/?section=nodes&action=withdraw&id=2', '/?section=nodes&action=withdraw&id=1', 'node-withdraw'];
        yield 'foreign node accept' => ['testplain', '/?section=nodes&action=accept&id=2', '/?section=nodes&action=accept&id=1', 'node-accept'];
        yield 'foreign node decline' => ['testplain', '/?section=nodes&action=decline&id=2', '/?section=nodes&action=decline&id=1', 'node-decline'];
        yield 'foreign node propose' => ['testuser', '/?section=nodes&action=proposeOwner&id=2', '/?section=nodes&action=proposeOwner&id=3', 'node-propose'];
        yield 'foreign device overview' => ['testfriend', '/?section=devices&id_nodes=1', null, null, 405];
        yield 'foreign IPv6 overview' => ['testfriend', '/?section=ip6&id_nodes=2', null, null, 405];
        yield 'foreign v642 overview' => ['testfriend', '/?section=v642&id_nodes=1', null, null, 405];
        yield 'foreign device insert' => ['testuser', '/?section=devices&action=insert&id_nodes=2', '/?section=devices&action=insert&id_nodes=1', 'device-insert'];
        yield 'foreign device update' => ['testuser', '/?section=devices&action=update&id=2', '/?section=devices&action=update&id=1', 'device-update'];
        yield 'foreign device delete' => ['testuser', '/?section=devices&action=delete&id=2', '/?section=devices&action=delete&id=1', 'device-delete'];
        yield 'foreign device move' => ['testuser', '/?section=devices&action=move&id=2', '/?section=devices&action=move&id=1', 'device-move'];
        yield 'foreign IPv6 move' => ['testuser', '/?section=devices&action=move6&id=3', '/?section=devices&action=move6&id=2', 'ip6-move'];
        yield 'foreign IPv6 insert' => ['testuser', '/?section=ip6&action=insert&id_nodes=2', '/?section=ip6&action=insert&id_nodes=1', 'ip6-insert'];
        yield 'foreign IPv6 update' => ['testuser', '/?section=ip6&action=update&id=3', '/?section=ip6&action=update&id=1', 'ip6-update'];
        yield 'foreign IPv6 delete' => ['testuser', '/?section=ip6&action=delete&id=3', '/?section=ip6&action=delete&id=1', 'ip6-delete'];
        yield 'foreign v642 insert' => ['testuser', '/?section=v642&action=insert&id_nodes=2', '/?section=v642&action=insert&id_nodes=3', 'v642-insert'];
        yield 'foreign v642 update' => ['testuser', '/?section=v642&action=update&id='.self::FOREIGN_V642, '/?section=v642&action=update&id=4', 'v642-update'];
        yield 'foreign v642 delete' => ['testuser', '/?section=v642&action=delete&id='.self::FOREIGN_V642, '/?section=v642&action=delete&id=4', 'v642-delete'];
    }

    /** Lets testtech create a v642 device on node 2, which testuser does not manage, and returns its id. */
    private function foreignV642(): int
    {
        $tech = $this->loggedIn('testtech');
        $path = '/?section=v642&action=insert&id_nodes=2';
        $response = $tech->post($path, ['name' => 'beta-v642', 'id_ips' => '201', '_csrf_token' => $tech->tokenFrom($path, 'v642-insert')]);
        self::assertSame(200, $response->getStatusCode());

        return (int) $this->db()->fetchOne("SELECT id FROM devices WHERE name = 'beta-v642'");
    }

    /**
     * PAR-MEM-18, PAR-NODE-*-neg, PAR-DEV-*-neg, PAR-IP6-*-neg, PAR-V642-*-neg: the direct URL of a foreign object gives
     * 403 for GET and for POST, and nothing changes. The POST carries a valid token of the same action, taken from an
     * object the actor may change (token ids are per action, not per object), so only the missing right refuses it.
     */
    #[DataProvider('foreignObjects')]
    public function testDirectUrlOfAForeignObjectIsDenied(string $actor, string $url, ?string $tokenPage, ?string $form, int $postStatus = 403): void
    {
        if (str_contains($url, self::FOREIGN_V642)) {
            $url = str_replace(self::FOREIGN_V642, (string) $this->foreignV642(), $url);
        }
        $browser = $this->loggedIn($actor);
        $token = null === $tokenPage || null === $form ? [] : ['_csrf_token' => $browser->tokenFrom($tokenPage, $form)];
        $this->mailpit('DELETE', '/api/v1/messages');
        $before = $this->state();

        self::assertSame(403, $browser->get($url)->getStatusCode(), 'GET '.$url);
        $fields = $token + ['name' => 'stolen', 'transform' => 'go', 'id_nodes' => '1', 'proposal' => '-2', 'recipient_type' => 'id', 'id_tech_c' => '8', 'id_ips' => '202'];
        self::assertSame($postStatus, $browser->post($url, $fields)->getStatusCode(), 'POST '.$url);

        self::assertSame($before, $this->state(), $url);
        self::assertSame([], $this->messages(), $url);
    }
}
