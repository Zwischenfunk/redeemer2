<?php

namespace App\Tests\Http;

use PHPUnit\Framework\Attributes\Depends;

/**
 * The mailbox check writes `verify` through the web server, outside any test transaction, so HttpStackTestCase
 * must put the table back. Without that, SeedDigestTest fails on the second run against the same stack.
 */
final class VerifyRestoreTest extends HttpStackTestCase
{
    public function testATestMayAddChangeAndRemoveCacheRows(): void
    {
        $db = $this->db();
        $db->executeStatement("INSERT INTO verify (hash, last_checked, code, ca, text) VALUES (?, now(), 250, 0, 'leak')", [md5('leak@example.net')]);
        $db->executeStatement("UPDATE verify SET text = 'changed', code = 550 WHERE hash = ?", [md5('testuser@example.test')]);

        self::assertSame(2, (int) $db->fetchOne('SELECT count(*) FROM verify'));
    }

    #[Depends('testATestMayAddChangeAndRemoveCacheRows')]
    public function testTheNextTestStartsWithTheSeededRowAgain(): void
    {
        $rows = $this->db()->fetchAllAssociative('SELECT hash, last_checked, code, ca, text FROM verify ORDER BY hash');

        self::assertSame(
            [['hash' => md5('testuser@example.test'), 'last_checked' => '2026-01-02 00:00:00', 'code' => 250, 'ca' => 550, 'text' => '250 2.1.5 Ok']],
            $rows,
        );
    }

    #[Depends('testTheNextTestStartsWithTheSeededRowAgain')]
    public function testADeletedSeedRowComesBack(): void
    {
        $this->db()->executeStatement('DELETE FROM verify');

        self::assertSame(0, (int) $this->db()->fetchOne('SELECT count(*) FROM verify'));
    }

    #[Depends('testADeletedSeedRowComesBack')]
    public function testTheSeedRowIsBackAfterADelete(): void
    {
        self::assertSame(1, (int) $this->db()->fetchOne('SELECT count(*) FROM verify WHERE hash = ?', [md5('testuser@example.test')]));
    }
}
