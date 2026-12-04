<?php

namespace App\Tests\Mailbox;

use App\Mailbox\CachedVerdict;
use App\Mailbox\MailboxChecker;
use App\Mailbox\ShortTermResult;
use App\Mailbox\SmtpRecipientProbe;
use App\Mailbox\Verdict;
use App\Tests\Mailbox\Support\ArrayShortTermState;
use App\Tests\Mailbox\Support\CallLog;
use App\Tests\Mailbox\Support\FakeVerifyCache;
use App\Tests\Mailbox\Support\FixedClock;
use App\Tests\Mailbox\Support\ScriptedProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PAR-MAIL-01..03 and PAR-MAIL-06: the order of the answers, the caches and the result codes of the checker.
 * Every collaborator is a fake; the clock is fixed, so the windows (5 min, 92 s, 15 min, 30 days) are exact.
 */
final class MailboxCheckerTest extends TestCase
{
    private const ADDRESS = 'user@example.net';
    private const DAY = 86400;

    private FixedClock $clock;
    private CallLog $log;
    private FakeVerifyCache $cache;
    private ArrayShortTermState $state;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->log = new CallLog();
        $this->cache = new FakeVerifyCache($this->log);
        $this->state = new ArrayShortTermState($this->log);
    }

    private function answering(string $code, string $text, string $catchAll = '0'): ScriptedProbe
    {
        return new ScriptedProbe(new Verdict($code, $text, $catchAll), $this->log);
    }

    private function checker(?ScriptedProbe $probe = null): MailboxChecker
    {
        return new MailboxChecker($this->cache, $probe ?? $this->answering('250', '250 2.1.5 Ok'), $this->clock);
    }

    private function now(): int
    {
        return $this->clock->timestamp();
    }

    /** PAR-MAIL-02 */
    public function testFormatFailureIsAnsweredFirstAndNeverStored(): void
    {
        $probe = $this->answering('250', '250 Ok');
        $this->state->waits['not an address'] = $this->now() + 100;
        $this->state->results['not an address'] = new ShortTermResult($this->now() + 100, new Verdict('250', '250 Ok', '0'));

        $status = $this->checker($probe)->check('not an address', 'f-email', false, $this->state);

        self::assertSame(
            ['mail' => 'not an address', 'code' => '000', 'formatvalidation' => false, 'verbose' => 'falsches E-Mail Format', 'id' => 'f-email', 'ca' => '0'],
            $status->toArray(),
        );
        self::assertSame([], $this->log->events, 'no cache lookup, no probe, nothing written');
        self::assertSame([], $this->cache->stored);
    }

    /** PAR-MAIL-02 */
    #[DataProvider('invalidAddresses')]
    public function testInvalidInputIsEchoedAsCleanText(string $input, string $echo): void
    {
        $status = $this->checker()->check($input);

        self::assertSame('000', $status->code);
        self::assertSame($echo, $status->mail);
        self::assertNotFalse(json_encode($status->toArray()), 'the answer must always be encodable as JSON');
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidAddresses(): iterable
    {
        yield 'plain text' => ['hello', 'hello'];
        yield 'empty' => ['', ''];
        yield 'control characters are removed' => ["a\x1b[31m@example.net\r\n", 'a[31m@example.net'];
        yield 'non-ASCII is kept as valid UTF-8' => ['ä@example.net', 'ä@example.net'];
        yield 'invalid UTF-8 is reduced to ASCII' => ["\xff\xfe@example.net", '@example.net'];
        yield 'long input is cut at the address limit' => [str_repeat('a', 300), str_repeat('a', 254)];
    }

    /** PAR-MAIL-01 */
    public function testIdIsEchoedAndKeptJsonSafe(): void
    {
        self::assertSame('', $this->checker()->check(self::ADDRESS)->id);
        self::assertSame('member-4', $this->checker()->check(self::ADDRESS, 'member-4')->id);

        $status = $this->checker()->check(self::ADDRESS, "a\x00\xffb\n".str_repeat('x', 200));

        self::assertSame('ab'.str_repeat('x', 98), $status->id);
        self::assertNotFalse(json_encode($status->toArray()));
    }

    /** PAR-MAIL-02, PAR-MAIL-03 */
    public function testAcceptedAddressIsProbedStoredAndRemembered(): void
    {
        $probe = $this->answering('250', '250 2.1.5 Ok');

        $status = $this->checker($probe)->check(self::ADDRESS, 'm-4', false, $this->state);

        self::assertSame(
            ['mail' => self::ADDRESS, 'code' => '250', 'formatvalidation' => true, 'verbose' => '250 2.1.5 Ok', 'id' => 'm-4', 'ca' => '0'],
            $status->toArray(),
        );
        self::assertSame([self::ADDRESS], $probe->probed);
        self::assertSame([[self::ADDRESS, '250', '0', '250 2.1.5 Ok']], $this->cache->stored);
        self::assertEquals(new ShortTermResult($this->now() + 300, new Verdict('250', '250 2.1.5 Ok', '0')), $this->state->results[self::ADDRESS]);
    }

    /** PAR-MAIL-02 */
    public function testCatchAllReplyCodeIsReportedAndStored(): void
    {
        $status = $this->checker($this->answering('250', '250 Ok', '250'))->check(self::ADDRESS);

        self::assertSame('250', $status->ca);
        self::assertSame([[self::ADDRESS, '250', '250', '250 Ok']], $this->cache->stored);
    }

    /** PAR-MAIL-02 */
    public function testRejectedRecipientIsShownWithAndStoredWithoutTheAddress(): void
    {
        $status = $this->checker($this->answering('554', '554 5.7.1 <user@example.net>: rejected', '550'))->check(self::ADDRESS);

        self::assertSame('554', $status->code);
        self::assertSame('554 5.7.1 <user@example.net>: rejected', $status->verbose);
        self::assertSame('550', $status->ca);
        self::assertSame([[self::ADDRESS, '554', '550', '554 5.7.1 <>: rejected']], $this->cache->stored);
    }

    /** PAR-MAIL-02 */
    #[DataProvider('noSuchMailboxReplies')]
    public function testNoSuchMailboxTextBecomesCode499(string $code, string $text): void
    {
        $status = $this->checker($this->answering($code, $text))->check(self::ADDRESS, '', false, $this->state);

        self::assertSame('499', $status->code);
        self::assertSame($text, $status->verbose, 'the reply line stays as the server sent it');
        self::assertSame([[self::ADDRESS, '499', '0', str_replace(self::ADDRESS, '', $text)]], $this->cache->stored);
        self::assertArrayNotHasKey(self::ADDRESS, $this->state->waits, '499 is decided before the greylist rule, as in the legacy script');
    }

    /** @return iterable<string, array{string, string}> */
    public static function noSuchMailboxReplies(): iterable
    {
        yield 'user unknown' => ['550', '550 5.1.1 User unknown'];
        yield 'mailbox unavailable' => ['550', '550 Requested action not taken: mailbox unavailable'];
        yield 'unknown user' => ['553', '553 sorry, unknown user'];
        yield 'misspelled unkown user' => ['550', '550 unkown user'];
        yield 'mailbox not found' => ['550', '550 mailbox not found'];
        yield 'does not exist' => ['550', '550 5.1.1 The account that you tried to reach does not exist'];
        yield 'no mailbox by that name' => ['550', '550 no mailbox by that name is currently available'];
        yield 'address invalid' => ['550', '550 Address invalid'];
        yield 'nosuchuser' => ['550', '550 5.1.1 <user@example.net>: Recipient address rejected: Nosuchuser'];
        yield 'user does not exist' => ['550', "550 User doesn't exist"];
        yield 'address unknown' => ['550', '550 address unknown'];
        yield 'no such recipient' => ['550', '550 no such recipient here'];
        yield 'mailbox with the address unknown' => ['550', '550 mailbox user@example.net unknown'];
        yield 'no mailbox here by that name' => ['550', '550 no mailbox here by that name'];
        yield 'case is ignored' => ['550', '550 USER UNKNOWN'];
        yield 'a temporary code with that text' => ['451', '451 4.1.1 user unknown'];
        yield 'an accepting code with that text' => ['250', '250 address unknown'];
    }

    /** PAR-MAIL-02 */
    #[DataProvider('repliesThatKeepTheirCode')]
    public function testOtherRepliesKeepTheirCode(string $code, string $text): void
    {
        self::assertSame($code, $this->checker($this->answering($code, $text))->check(self::ADDRESS)->code);
    }

    /** @return iterable<string, array{string, string}> */
    public static function repliesThatKeepTheirCode(): iterable
    {
        yield 'accepted' => ['250', '250 2.1.5 Ok'];
        yield 'relay denied' => ['554', '554 5.7.1 Relay access denied'];
        yield 'mailbox full' => ['552', '552 5.2.2 mailbox full'];
        yield 'the probe failure code 999 is not a mailbox verdict' => ['999', 'failed: the reply is not SMTP: user unknown'];
        yield 'the probe failure code 998 is not a mailbox verdict' => ['998', 'All connection attempts failed: does not exist'];
    }

    /** PAR-MAIL-02 */
    #[DataProvider('addressesWithPatternCharacters')]
    public function testTheAddressInTheNoSuchMailboxPatternIsQuoted(string $address, string $text, string $expectedCode): void
    {
        self::assertSame($expectedCode, $this->checker($this->answering('550', $text))->check($address)->code);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function addressesWithPatternCharacters(): iterable
    {
        yield 'plus sign' => ['first.last+tag@example.net', '550 mailbox first.last+tag@example.net unknown', '499'];
        yield 'slash is the pattern delimiter' => ['a/b@example.net', '550 mailbox a/b@example.net unknown', '499'];
        yield 'a bar must not split the pattern' => ['a.|.b@example.net', '550 5.2.2 mailbox ax is over quota', '550'];
    }

    /** PAR-MAIL-03 */
    #[DataProvider('greylistReplies')]
    public function testGreylistedReplyIsNotStoredAndStartsTheFifteenMinuteWait(string $code, string $text): void
    {
        $status = $this->checker($this->answering($code, $text))->check(self::ADDRESS, '', false, $this->state);

        self::assertSame($code, $status->code);
        self::assertSame($text, $status->verbose);
        self::assertSame([], $this->cache->stored, 'a greylist answer says nothing about the mailbox');
        self::assertSame($this->now() + 900, $this->state->waits[self::ADDRESS]);
        self::assertEquals(new ShortTermResult($this->now() + 300, new Verdict($code, $text, '0')), $this->state->results[self::ADDRESS]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function greylistReplies(): iterable
    {
        yield '450' => ['450', '450 4.2.0 Try again later'];
        yield '451' => ['451', '451 4.7.1 Please retry'];
        yield '452' => ['452', '452 4.2.2 Try later'];
        yield '454' => ['454', '454 4.7.1 Try again'];
        yield 'text with greylist' => ['550', '550 5.7.1 Greylisted, please try again in 5 minutes'];
        yield 'text with greylist in capitals' => ['421', '421 GREYLIST'];
    }

    /** PAR-MAIL-03 */
    public function testOtherTemporaryRepliesAreStoredAndStartNoWait(): void
    {
        $this->checker($this->answering('421', '421 4.7.0 Try again later'))->check(self::ADDRESS, '', false, $this->state);

        self::assertSame([[self::ADDRESS, '421', '0', '421 4.7.0 Try again later']], $this->cache->stored);
        self::assertSame([], $this->state->waits);
    }

    /** PAR-MAIL-03 */
    public function testGreylistWaitAnswers498WithTheRemainingSecondsAndDoesNotProbe(): void
    {
        $this->state->waits[self::ADDRESS] = $this->now() + 120;
        $probe = $this->answering('250', '250 Ok');

        $status = $this->checker($probe)->check(self::ADDRESS, 'row-7', false, $this->state);

        self::assertSame(
            ['mail' => self::ADDRESS, 'code' => '498', 'formatvalidation' => true, 'verbose' => 'Greylist-Wartezeit: 120sek', 'id' => 'row-7', 'ca' => '0'],
            $status->toArray(),
        );
        self::assertSame([], $this->log->events, 'neither the database nor the mail server is asked');
    }

    /** PAR-MAIL-03 */
    public function testGreylistWaitEndsAtItsTimestamp(): void
    {
        $this->state->waits[self::ADDRESS] = $this->now() + 120;
        $checker = $this->checker();

        $this->clock->advance(119);
        $waiting = $checker->check(self::ADDRESS, '', false, $this->state);
        $this->clock->advance(1);
        $done = $checker->check(self::ADDRESS, '', false, $this->state);

        self::assertSame(['498', 'Greylist-Wartezeit: 1sek'], [$waiting->code, $waiting->verbose]);
        self::assertSame('250', $done->code);
    }

    /** PAR-MAIL-03 */
    public function testGreylistWaitComesBeforeTheRememberedResult(): void
    {
        $this->state->waits[self::ADDRESS] = $this->now() + 600;
        $this->state->results[self::ADDRESS] = new ShortTermResult($this->now() + 200, new Verdict('451', '451 4.7.1 Greylisted', '0'));

        self::assertSame('498', $this->checker()->check(self::ADDRESS, '', false, $this->state)->code);
    }

    /** PAR-MAIL-03 */
    public function testRememberedResultIsAnsweredWithTheCachedPrefix(): void
    {
        $this->state->results[self::ADDRESS] = new ShortTermResult($this->now() + 100, new Verdict('550', '550 5.1.1 nope', '250'));
        $probe = $this->answering('250', '250 Ok');

        $status = $this->checker($probe)->check(self::ADDRESS, 'x', false, $this->state);

        self::assertSame(
            ['mail' => self::ADDRESS, 'code' => '550', 'formatvalidation' => true, 'verbose' => 'Cached: 550 5.1.1 nope', 'id' => 'x', 'ca' => '250'],
            $status->toArray(),
        );
        self::assertSame([], $this->log->events);
    }

    /** PAR-MAIL-03 */
    public function testPendingMarkerIsAnsweredWithoutPrefix(): void
    {
        $this->state->results[self::ADDRESS] = new ShortTermResult($this->now() + 50, new Verdict('001', 'Prüfung läuft...', '0'));

        $status = $this->checker()->check(self::ADDRESS, '', false, $this->state);

        self::assertSame(['001', 'Prüfung läuft...', '0'], [$status->code, $status->verbose, $status->ca]);
        self::assertSame([], $this->log->events);
    }

    /** PAR-MAIL-03 */
    public function testRememberedResultIsNotUsedFromItsTimestampOn(): void
    {
        $this->state->results[self::ADDRESS] = new ShortTermResult($this->now(), new Verdict('550', '550 old', '0'));
        $probe = $this->answering('250', '250 fresh');

        $status = $this->checker($probe)->check(self::ADDRESS, '', false, $this->state);

        self::assertSame('250 fresh', $status->verbose);
        self::assertSame([self::ADDRESS], $probe->probed);
    }

    /** PAR-MAIL-03 */
    public function testStateIsKeptPerExactAddress(): void
    {
        $this->state->waits['other@example.net'] = $this->now() + 100;
        $this->state->results['User@example.net'] = new ShortTermResult($this->now() + 100, new Verdict('550', '550 x', '0'));

        $status = $this->checker()->check(self::ADDRESS, '', false, $this->state);

        self::assertSame('250', $status->code);
    }

    /** PAR-MAIL-03 */
    public function testFreshDatabaseRowAnswersWithItsDateAndIsRememberedForFiveMinutes(): void
    {
        $this->cache->put(self::ADDRESS, new CachedVerdict(new Verdict('250', '250 2.1.5 Ok', '550'), '02.01.2026', self::DAY));
        $probe = $this->answering('554', '554 no');

        $status = $this->checker($probe)->check(self::ADDRESS, 'm-1', false, $this->state);

        self::assertSame(
            ['mail' => self::ADDRESS, 'code' => '250', 'formatvalidation' => true, 'verbose' => '02.01.2026: 250 2.1.5 Ok', 'id' => 'm-1', 'ca' => '550'],
            $status->toArray(),
        );
        self::assertSame([], $probe->probed);
        self::assertSame([], $this->cache->stored);
        self::assertEquals(new ShortTermResult($this->now() + 300, new Verdict('250', '250 2.1.5 Ok', '550')), $this->state->results[self::ADDRESS]);
    }

    /** PAR-MAIL-03 */
    #[DataProvider('rowAges')]
    public function testDatabaseRowIsFreshForThirtyDays(int $ageSeconds, bool $fresh): void
    {
        $this->cache->put(self::ADDRESS, new CachedVerdict(new Verdict('250', '250 Ok', '0'), '01.01.2026', $ageSeconds));
        $probe = $this->answering('550', '550 5.1.1 changed');

        $status = $this->checker($probe)->check(self::ADDRESS);

        self::assertSame($fresh ? '250' : '550', $status->code);
        self::assertSame($fresh ? [] : [self::ADDRESS], $probe->probed);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function rowAges(): iterable
    {
        yield 'a second old' => [1, true];
        yield 'a day short of 30 days' => [29 * self::DAY, true];
        yield 'a second short of 30 days' => [30 * self::DAY - 1, true];
        yield 'exactly 30 days' => [30 * self::DAY, false];
        yield 'a year' => [365 * self::DAY, false];
    }

    /** PAR-MAIL-06 */
    public function testForceSkipsTheDatabaseCache(): void
    {
        $this->cache->put(self::ADDRESS, new CachedVerdict(new Verdict('250', '250 Ok', '0'), '01.03.2026', 60));
        $probe = $this->answering('550', '550 5.7.1 rejected now');

        $status = $this->checker($probe)->check(self::ADDRESS, '', true);

        self::assertSame('550', $status->code);
        self::assertSame([self::ADDRESS], $probe->probed);
        self::assertSame([[self::ADDRESS, '550', '0', '550 5.7.1 rejected now']], $this->cache->stored, 'the forced result replaces the old row');
    }

    /** PAR-MAIL-06 */
    public function testWithoutShortTermStateTheDatabaseCacheStillAnswers(): void
    {
        $this->cache->put(self::ADDRESS, new CachedVerdict(new Verdict('550', '550 5.1.1 nope', '0'), '01.03.2026', 60));
        $probe = $this->answering('250', '250 Ok');

        $status = $this->checker($probe)->check(self::ADDRESS);

        self::assertSame(['550', '01.03.2026: 550 5.1.1 nope'], [$status->code, $status->verbose]);
        self::assertSame([], $probe->probed);
    }

    /** PAR-MAIL-06 */
    public function testWithoutShortTermStateAProbeIsStoredAndAGreylistAnswerIsNot(): void
    {
        $probe = $this->answering('550', '550 5.7.1 rejected');
        self::assertSame('550', $this->checker($probe)->check(self::ADDRESS)->code);
        self::assertSame([[self::ADDRESS, '550', '0', '550 5.7.1 rejected']], $this->cache->stored);

        $this->cache->stored = [];
        self::assertSame('451', $this->checker($this->answering('451', '451 4.7.1 Greylisted'))->check(self::ADDRESS)->code);
        self::assertSame([], $this->cache->stored);
    }

    /** PAR-MAIL-01 */
    public function testSessionIsReleasedBeforeTheProbeAndTheResultIsRememberedAfterwards(): void
    {
        $this->checker(new ScriptedProbe(new Verdict('250', '250 Ok'), $this->log))->check(self::ADDRESS, '', false, $this->state);

        self::assertSame(
            ['cache.find', 'state.remember 001', 'state.save', 'probe', 'cache.store', 'state.remember 250'],
            $this->log->events,
        );
        self::assertSame(1, $this->state->saves);
    }

    /** PAR-MAIL-03 */
    /** A check (DNS and SMTP) must end while the marker still stands, or a second request would start a second probe. */
    public function testPendingMarkerOutlivesTheLongestCheck(): void
    {
        self::assertLessThan(MailboxChecker::PENDING_SECONDS, SmtpRecipientProbe::CHECK_SECONDS);
    }

    public function testPendingMarkerLastsNinetyTwoSecondsAndIsInPlaceWhileTheProbeRuns(): void
    {
        $seen = null;
        $probe = new ScriptedProbe(function () use (&$seen): Verdict {
            $seen = $this->state->results[self::ADDRESS] ?? null;

            return new Verdict('250', '250 Ok');
        }, $this->log);

        $this->checker($probe)->check(self::ADDRESS, '', false, $this->state);

        self::assertEquals(new ShortTermResult($this->now() + 92, new Verdict('001', 'Prüfung läuft...', '0')), $seen);
        self::assertSame('250', $this->state->results[self::ADDRESS]->verdict->code, 'the result replaces the marker');
    }

    /** PAR-MAIL-03 */
    public function testWindowsStartWhenTheProbeIsDone(): void
    {
        $start = $this->now();
        $probe = new ScriptedProbe(function (): Verdict {
            $this->clock->advance(25);

            return new Verdict('451', '451 4.7.1 Greylisted');
        }, $this->log);

        $this->checker($probe)->check(self::ADDRESS, '', false, $this->state);

        self::assertSame($start + 25 + 300, $this->state->results[self::ADDRESS]->until);
        self::assertSame($start + 25 + 900, $this->state->waits[self::ADDRESS]);
    }

    /** PAR-MAIL-04 */
    #[DataProvider('probeFailures')]
    public function testProbeFailuresAreShownAndStoredLikeAnyOtherResult(string $code, string $text): void
    {
        $status = $this->checker($this->answering($code, $text))->check(self::ADDRESS, '', false, $this->state);

        self::assertSame([$code, $text, '0'], [$status->code, $status->verbose, $status->ca]);
        self::assertSame([[self::ADDRESS, $code, '0', $text]], $this->cache->stored);
        self::assertSame([], $this->state->waits);
    }

    /** @return iterable<string, array{string, string}> */
    public static function probeFailures(): iterable
    {
        yield '994 no mail host' => ['994', 'MX records not found or an error occurred'];
        yield '996 no usable address' => ['996', 'The MX records name no usable mail host'];
        yield '998 every connection failed' => ['998', 'All connection attempts failed: connection refused'];
        yield '999 the dialogue broke off' => ['999', 'failed: the server closed the connection'];
    }

    /** PAR-MAIL-02 */
    public function testReplyTextIsCleanedAndCutBeforeItIsShownAndStored(): void
    {
        $clean = '550 5.1.1 user@example.net rejected[31mand it goes on '.str_repeat('x', 400);
        $raw = "550 5.1.1 user@example.net rejected\x1b[31m\r\nand it goes on ".str_repeat('x', 400);

        $status = $this->checker($this->answering('550', $raw))->check(self::ADDRESS);

        self::assertSame(substr($clean, 0, 300), $status->verbose);
        self::assertSame([[self::ADDRESS, '550', '0', substr(str_replace(self::ADDRESS, '', $clean), 0, 300)]], $this->cache->stored);
    }

    /** PAR-MAIL-02 */
    public function testTextIsCutAtThreeHundredCharactersNotBytes(): void
    {
        $this->checker($this->answering('550', '550 '.str_repeat('ä', 400)))->check(self::ADDRESS);

        $stored = $this->cache->stored[0][3];
        self::assertSame(300, mb_strlen($stored));
        self::assertTrue(mb_check_encoding($stored, 'UTF-8'));
    }

    /** PAR-MAIL-06 */
    public function testTheDialogueTraceReachesTheCaller(): void
    {
        $lines = [];
        $probe = new ScriptedProbe(new Verdict('250', '250 Ok'), $this->log, ['connect 192.0.2.10:25 (mx.example.net)', '> HELO example.test']);

        $this->checker($probe)->check(self::ADDRESS, '', false, null, function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(['connect 192.0.2.10:25 (mx.example.net)', '> HELO example.test'], $lines);
    }

    /** PAR-MAIL-01 */
    public function testTheAddressIsUsedExactlyAsGivenAsKey(): void
    {
        $probe = $this->answering('250', '250 Ok');

        $this->checker($probe)->check('User@Example.net');

        self::assertSame(['User@Example.net'], $probe->probed);
        self::assertSame('User@Example.net', $this->cache->stored[0][0]);
    }
}
