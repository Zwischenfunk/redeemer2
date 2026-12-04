<?php

namespace App\Tests\Mailbox;

use App\Mailbox\SessionShortTermState;
use App\Mailbox\ShortTermResult;
use App\Mailbox\Verdict;
use App\Tests\Mailbox\Support\FixedClock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * PAR-MAIL-01: the short-term memory lives in the Symfony session, one small object per request.
 * The real session lock is covered by the stack test `SessionLockTest`.
 */
final class SessionShortTermStateTest extends TestCase
{
    private Session $session;
    private FixedClock $clock;
    private SessionShortTermState $state;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->clock = new FixedClock();
        $this->state = new SessionShortTermState($this->session, $this->clock);
    }

    private function answer(int $seconds, string $code = '250'): ShortTermResult
    {
        return new ShortTermResult($this->clock->timestamp() + $seconds, new Verdict($code, $code.' 2.1.5 Ok', '550'));
    }

    /** PAR-MAIL-01 */
    public function testNothingIsKnownAboutAnUnseenAddress(): void
    {
        self::assertNull($this->state->greylistUntil('a@example.net'));
        self::assertNull($this->state->result('a@example.net'));
    }

    /** PAR-MAIL-03 */
    public function testGreylistWaitIsKeptPerAddress(): void
    {
        $this->state->holdGreylist('a@example.net', $this->clock->timestamp() + 900);

        self::assertSame($this->clock->timestamp() + 900, $this->state->greylistUntil('a@example.net'));
        self::assertNull($this->state->greylistUntil('b@example.net'));
    }

    /** PAR-MAIL-02 */
    public function testResultKeepsEveryFieldAndIsKeptPerAddress(): void
    {
        $this->state->remember('a@example.net', $this->answer(300));

        self::assertEquals($this->answer(300), $this->state->result('a@example.net'));
        self::assertNull($this->state->result('b@example.net'));
    }

    /** PAR-MAIL-01 */
    public function testStateLivesInTheSessionNotInTheObject(): void
    {
        $this->state->remember('a@example.net', $this->answer(300));
        $this->state->holdGreylist('b@example.net', $this->clock->timestamp() + 900);

        $nextRequest = new SessionShortTermState($this->session, $this->clock);

        self::assertEquals($this->answer(300), $nextRequest->result('a@example.net'));
        self::assertSame($this->clock->timestamp() + 900, $nextRequest->greylistUntil('b@example.net'));
    }

    /** PAR-MAIL-01 */
    public function testSessionHoldsOnlyPlainValuesNoObjects(): void
    {
        $this->state->remember('a@example.net', $this->answer(300));
        $this->state->holdGreylist('b@example.net', $this->clock->timestamp() + 900);

        self::assertSame(
            [
                'waits' => ['b@example.net' => $this->clock->timestamp() + 900],
                'results' => ['a@example.net' => ['until' => $this->clock->timestamp() + 300, 'code' => '250', 'line' => '250 2.1.5 Ok', 'catchAll' => '550']],
            ],
            $this->session->get(SessionShortTermState::ATTRIBUTE),
        );
    }

    /** PAR-MAIL-01 */
    public function testWritingAnEntryDropsEntriesThatHaveExpired(): void
    {
        $this->state->remember('old@example.net', $this->answer(92, '001'));
        $this->state->holdGreylist('old@example.net', $this->clock->timestamp() + 900);
        $this->clock->advance(92);

        $this->state->remember('new@example.net', $this->answer(300));

        self::assertNull($this->state->result('old@example.net'));
        self::assertNotNull($this->state->greylistUntil('old@example.net'));
        self::assertNotNull($this->state->result('new@example.net'));

        $this->clock->advance(900);
        $this->state->holdGreylist('other@example.net', $this->clock->timestamp() + 900);

        self::assertNull($this->state->greylistUntil('old@example.net'));
        self::assertNull($this->state->result('new@example.net'));
    }

    /** PAR-MAIL-01 */
    public function testEntriesThatAreStillValidSurviveWrites(): void
    {
        $this->state->remember('a@example.net', $this->answer(300));
        $this->clock->advance(299);

        $this->state->remember('b@example.net', $this->answer(300));

        self::assertNotNull($this->state->result('a@example.net'));
    }

    /** PAR-MAIL-01 */
    public function testNumberOfEntriesIsCappedAndTheOldestAreDropped(): void
    {
        $max = SessionShortTermState::MAX_ENTRIES;
        for ($i = 0; $i < $max + 5; ++$i) {
            $this->state->remember('r'.$i.'@example.net', $this->answer(100 + $i));
            $this->state->holdGreylist('w'.$i.'@example.net', $this->clock->timestamp() + 100 + $i);
        }

        $kept = $this->session->get(SessionShortTermState::ATTRIBUTE);
        self::assertCount($max, $kept['results']);
        self::assertCount($max, $kept['waits']);
        self::assertNull($this->state->result('r0@example.net'));
        self::assertNull($this->state->result('r4@example.net'));
        self::assertNotNull($this->state->result('r5@example.net'));
        self::assertNotNull($this->state->result('r'.($max + 4).'@example.net'));
        self::assertNull($this->state->greylistUntil('w4@example.net'));
        self::assertNotNull($this->state->greylistUntil('w'.($max + 4).'@example.net'));
    }

    /** PAR-MAIL-01 */
    public function testSaveClosesTheSessionAndALaterWriteOpensItAgainWithoutLosingData(): void
    {
        $this->state->remember('a@example.net', $this->answer(92, '001'));
        self::assertTrue($this->session->isStarted());

        $this->state->save();
        self::assertFalse($this->session->isStarted());

        $this->state->remember('a@example.net', $this->answer(300));
        $this->state->holdGreylist('b@example.net', $this->clock->timestamp() + 900);

        self::assertTrue($this->session->isStarted());
        self::assertEquals($this->answer(300), $this->state->result('a@example.net'));
        self::assertNotNull($this->state->greylistUntil('b@example.net'));
    }
}
