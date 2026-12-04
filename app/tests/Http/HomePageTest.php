<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * PAR-HOME-01 to -03 and -05, PAR-EXT-04: the home page of a member. Seed roles: testadmin and testuser 3, testowner2
 * 4, testfriend 6, testhonor 7, testplain only 32 (application pending). The association has 6 members: 4 ordinary,
 * 1 extraordinary, 1 honorary.
 */
final class HomePageTest extends HttpStackTestCase
{
    private const COUNTS = 'Der Verein besteht derzeit aus 6 Mitgliedern:';
    private const APPLICATION = '<a href="https://wiki.funkfeuer.at/images/f/fb/Mitgliedsantrag-Funkfeuer-Wien.pdf">Antragsformular</a>';

    /** @return iterable<string, array{string, list<int>, string, bool}> member, extra roles, status text, counts visible */
    public static function statuses(): iterable
    {
        yield 'ordinary' => ['testuser', [], 'ordentliches Mitglied', true];
        yield 'extraordinary' => ['testowner2', [], 'außerordentliches Mitglied', true];
        yield 'honorary' => ['testhonor', [], 'Ehrenmitglied', true];
        yield 'supporting' => ['testfriend', [], 'förderndes Mitglied', false];
        yield 'no member' => ['testfriend', [5], 'förderndes Mitglied, kein Mitglied', false];
        // The legacy page tests the alphabetically first label, so mixed roles hide the counts.
        yield 'ordinary and no member' => ['testuser', [5], 'kein Mitglied, ordentliches Mitglied', false];
        yield 'ordinary and supporting' => ['testuser', [6], 'förderndes Mitglied, ordentliches Mitglied', false];
        yield 'honorary and extraordinary' => ['testhonor', [4], 'Ehrenmitglied, außerordentliches Mitglied', true];
    }

    /**
     * PAR-HOME-01, PAR-HOME-02: the status lists the labels of roles 3 to 7; the counts show only if the alphabetically
     * first label is ordinary, extraordinary or honorary.
     *
     * @param list<int> $extraRoles
     */
    #[DataProvider('statuses')]
    public function testStatusAndCountsFollowTheRoles(string $nickname, array $extraRoles, string $status, bool $counts): void
    {
        $id = (int) $this->db()->fetchOne('SELECT id FROM members WHERE nickname = ?', [$nickname]);
        foreach ($extraRoles as $role) {
            $this->db()->executeStatement('INSERT INTO members_roles (id_roles, id_members) VALUES (?, ?)', [$role, $id]);
        }

        $home = $this->loggedIn($nickname)->get('/')->getContent();

        self::assertMatchesRegularExpression('#<dt>Mitglieds-Status</dt>\s*<dd>\s*'.preg_quote($status, '#').'\s*</dd>#', $home);
        self::assertStringNotContainsString(self::APPLICATION, $home);
        if ($counts) {
            self::assertMatchesRegularExpression('#Der Verein besteht derzeit aus 6 Mitgliedern:\s*4 ordentliche,\s*1 außerordentliches\s*und 1 Ehrenmitglied\.#', $home);
        } else {
            self::assertStringNotContainsString(self::COUNTS, $home);
        }
    }

    /** PAR-HOME-01, PAR-EXT-04: without a role 3 to 7 the status is "unbestimmt" with the unchanged application link. */
    public function testMemberWithoutRoleSeesTheApplicationForm(): void
    {
        $home = $this->loggedIn('testplain')->get('/')->getContent();

        self::assertMatchesRegularExpression('#<dd>\s*unbestimmt · '.preg_quote(self::APPLICATION, '#').'\s*</dd>#', $home);
        self::assertStringNotContainsString(self::COUNTS, $home);
    }

    /** PAR-HOME-03: the own data with name, address, phone and mail plus the mailbox status of the own address. */
    public function testOwnDataWithMailboxStatus(): void
    {
        $home = $this->loggedIn('testuser')->get('/')->getContent();

        self::assertStringContainsString('<dt>Name</dt><dd>Uli User</dd>', $home);
        self::assertStringContainsString('<dt>Adresse</dt><dd>Testgasse 3, 1020 Wien</dd>', $home);
        self::assertStringContainsString('<dt>Telefon</dt><dd>+4310000003</dd>', $home);
        self::assertStringContainsString('<dt>Mobiltelefon</dt><dd>+436640000003</dd>', $home);
        self::assertMatchesRegularExpression('#<dt>E-Mail-Adresse</dt><dd>testuser@example\.test <span data-mail-status data-member-id="3" data-address="testuser@example\.test"#', $home);
    }

    /**
     * PAR-HOME-05: a node or device counts as online if last_seen is less than 4 hours old and not a midnight
     * placeholder. testuser owns alpha (alpha-r1 1, alpha-v642 4, IPv6 1, 2, 4, 5) and gamma (gamma-r1 3).
     */
    public function testOnlineStatisticsUseFourHoursAndColours(): void
    {
        $db = $this->db();
        $db->executeStatement("UPDATE nodes SET last_seen = now() - interval '1 hour' WHERE id = 1");
        $db->executeStatement("UPDATE nodes SET last_seen = now() - interval '5 hours' WHERE id = 3");
        $db->executeStatement('UPDATE devices SET last_seen = NULL WHERE id IN (1, 3)');
        // A midnight value is the legacy placeholder for "never", even if it is recent.
        $db->executeStatement("UPDATE devices SET last_seen = date_trunc('day', now()) + interval '1 day' WHERE id = 4");
        $db->executeStatement("UPDATE ip6 SET last_seen = now() - interval '3 hours' WHERE id IN (1, 2, 4, 5)");

        $home = $this->loggedIn('testuser')->get('/')->getContent();

        self::assertMatchesRegularExpression('#<th scope="row">Eigene Nodes</th>\s*<td>2</td>\s*<td>2</td>\s*<td>\s*<span class="online-fair">1 \(50%\)</span>\s*</td>\s*<td>3</td>\s*<td>\s*<span class="online-poor">0 \(0%\)</span>\s*</td>\s*<td>4</td>\s*<td>\s*<span class="online-good">4 \(100%\)</span>#', $home);
        self::assertStringContainsString('<th scope="col">Devices (v6)</th>', $home);
        // One group only: no sum row.
        self::assertStringNotContainsString('Summe', $home);
    }

    /** PAR-HOME-05: the v6 columns appear only if a node of the member has an IPv6 address. */
    public function testIpv6ColumnsOnlyWithIpv6Addresses(): void
    {
        $home = $this->loggedIn('testtech')->get('/')->getContent();

        self::assertStringContainsString('<th scope="row">Eigene Nodes</th>', $home);
        self::assertStringContainsString('<th scope="row">Tech-C</th>', $home);
        self::assertStringContainsString('Devices (v6)', $home);

        $this->db()->executeStatement('DELETE FROM ip6 WHERE id = 3');
        $home = $this->loggedIn('testtech')->get('/')->getContent();
        self::assertStringContainsString('Devices (v4)', $home);
        self::assertStringNotContainsString('Devices (v6)', $home);
        self::assertStringContainsString('<th scope="row">Summe</th>', $home);
    }
}
