<?php

namespace App\Tests\Stack;

use App\Mailbox\DbalVerifyCache;
use App\Mailbox\Verdict;
use Doctrine\DBAL\Connection;

/**
 * PAR-MAIL-03: the database cache against the real `verify` table. Every test runs in a transaction that is rolled back.
 */
final class DbalVerifyCacheTest extends StackTestCase
{
    private const HASH_OF_SEEDED_ADDRESS = 'a34f3ef8743a029e47e41ace516e165c';

    private function cache(Connection $db): DbalVerifyCache
    {
        return new DbalVerifyCache($db);
    }

    public function testUnknownAddressIsNotFound(): void
    {
        $this->rollingBack(function (Connection $db): void {
            self::assertNull($this->cache($db)->find('nobody@example.net'));
        });
    }

    public function testTheSeededRowIsReadWithPaddedCodeAndDate(): void
    {
        $this->rollingBack(function (Connection $db): void {
            self::assertSame(self::HASH_OF_SEEDED_ADDRESS, md5('testuser@example.test'));

            $row = $this->cache($db)->find('testuser@example.test');

            self::assertNotNull($row);
            self::assertSame(['250', '550', '250 2.1.5 Ok', '02.01.2026'], [$row->verdict->code, $row->verdict->catchAll, $row->verdict->text, $row->checkedOn]);
            self::assertGreaterThan(0, $row->ageSeconds);
        });
    }

    public function testStoredAnswerIsFoundAsFresh(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $cache = $this->cache($db);

            $cache->store('new@example.net', new Verdict('550', '550 5.1.1 <> unknown', '250'));
            $row = $cache->find('new@example.net');

            self::assertNotNull($row);
            self::assertSame(['550', '250', '550 5.1.1 <> unknown'], [$row->verdict->code, $row->verdict->catchAll, $row->verdict->text]);
            self::assertMatchesRegularExpression('/^\d{2}\.\d{2}\.\d{4}$/', $row->checkedOn);
            self::assertGreaterThanOrEqual(0, $row->ageSeconds);
            self::assertLessThan(60, $row->ageSeconds);
        });
    }

    public function testStoreReplacesTheRowOfTheSameAddressAndRefreshesTheTime(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $cache = $this->cache($db);
            $cache->store('twice@example.net', new Verdict('250', '250 first', '0'));
            $db->executeStatement("UPDATE verify SET last_checked = now() - interval '40 days' WHERE hash = ?", [md5('twice@example.net')]);
            self::assertGreaterThan(30 * 86400, $cache->find('twice@example.net')?->ageSeconds);

            $cache->store('twice@example.net', new Verdict('554', '554 second', '550'));
            $row = $cache->find('twice@example.net');

            self::assertNotNull($row);
            self::assertSame(['554', '550', '554 second'], [$row->verdict->code, $row->verdict->catchAll, $row->verdict->text]);
            self::assertLessThan(60, $row->ageSeconds);
            self::assertSame(1, (int) $db->fetchOne('SELECT count(*) FROM verify WHERE hash = ?', [md5('twice@example.net')]));
        });
    }

    public function testAgeIsMeasuredByTheDatabaseClock(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $cache = $this->cache($db);
            $cache->store('aged@example.net', new Verdict('250', '250 Ok', '0'));

            $db->executeStatement("UPDATE verify SET last_checked = now() - interval '29 days' WHERE hash = ?", [md5('aged@example.net')]);
            $young = $cache->find('aged@example.net')?->ageSeconds;
            $db->executeStatement("UPDATE verify SET last_checked = now() - interval '31 days' WHERE hash = ?", [md5('aged@example.net')]);
            $old = $cache->find('aged@example.net')?->ageSeconds;

            self::assertEqualsWithDelta(29 * 86400, $young, 5);
            self::assertEqualsWithDelta(31 * 86400, $old, 5);
        });
    }

    public function testKeyIsTheMd5OfTheExactAddress(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $cache = $this->cache($db);

            $cache->store('User@Example.net', new Verdict('250', '250 upper', '0'));
            $cache->store('user@example.net', new Verdict('550', '550 lower', '0'));

            self::assertSame('250 upper', $cache->find('User@Example.net')?->verdict->text);
            self::assertSame('550 lower', $cache->find('user@example.net')?->verdict->text);
            self::assertSame(1, (int) $db->fetchOne('SELECT count(*) FROM verify WHERE hash = md5(?)', ['User@Example.net']));
        });
    }

    public function testCodeIsStoredAsNumberAndReadBackWithThreeDigits(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $cache = $this->cache($db);

            $cache->store('zero@example.net', new Verdict('000', 'falsches E-Mail Format', '0'));

            self::assertSame(0, (int) $db->fetchOne('SELECT code FROM verify WHERE hash = ?', [md5('zero@example.net')]));
            self::assertSame('000', $cache->find('zero@example.net')?->verdict->code);
        });
    }

    public function testLongTextWithUmlautsFitsTheColumn(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $text = '550 '.str_repeat('ä', 296);
            $this->cache($db)->store('umlaut@example.net', new Verdict('550', $text, '0'));

            self::assertSame($text, $this->cache($db)->find('umlaut@example.net')?->verdict->text);
        });
    }

    public function testRowsWithoutTimeOrCodeAreIgnoredAndMissingValuesGetDefaults(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $db->executeStatement('INSERT INTO verify (hash, last_checked, code, ca, text) VALUES (?, NULL, 250, 0, ?)', [md5('notime@example.net'), '250 Ok']);
            $db->executeStatement("INSERT INTO verify (hash, last_checked, code, ca, text) VALUES (?, now(), NULL, 0, 'x')", [md5('nocode@example.net')]);
            $db->executeStatement('INSERT INTO verify (hash, last_checked, code, ca, text) VALUES (?, now(), 250, NULL, NULL)', [md5('nulls@example.net')]);
            $cache = $this->cache($db);

            self::assertNull($cache->find('notime@example.net'));
            self::assertNull($cache->find('nocode@example.net'));
            $row = $cache->find('nulls@example.net');
            self::assertNotNull($row);
            self::assertSame(['250', '0', ''], [$row->verdict->code, $row->verdict->catchAll, $row->verdict->text]);
        });
    }
}
