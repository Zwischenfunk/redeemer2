<?php

namespace App\Tests\Stack;

use App\Mailbox\MailboxChecker;
use App\Mailbox\ProbeResult;
use App\Mailbox\SessionShortTermState;
use App\Mailbox\ShortTermResult;
use App\Tests\Mailbox\Support\FakeVerifyCache;
use App\Tests\Mailbox\Support\FixedClock;
use App\Tests\Mailbox\Support\ScriptedProbe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\NativeFileSessionHandler;
use Symfony\Component\HttpFoundation\Session\Storage\NativeSessionStorage;

/**
 * PAR-MAIL-01: a probe can take up to 30 seconds. The PHP session lock must not be held that long, or every other request
 * of the member waits (legacy: `session_write_close()` before the probe). This test uses real file sessions in the session
 * volume of the stack, the same handler that PHP-FPM uses, and tries to take the lock of the session file from a second file handle.
 */
final class SessionLockTest extends TestCase
{
    private string $directory;
    private string $id = '';

    protected function setUp(): void
    {
        $this->directory = (string) getenv('SESSION_SAVE_PATH');
        self::assertDirectoryIsWritable($this->directory, 'SESSION_SAVE_PATH must name the writable session volume of the stack.');
    }

    protected function tearDown(): void
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        if ('' !== $this->id) {
            @unlink($this->file());
        }
    }

    private function file(): string
    {
        return $this->directory.'/sess_'.$this->id;
    }

    private function openSession(?string $id = null): Session
    {
        $session = new Session(new NativeSessionStorage([
            'name' => 'mailbox_lock_test',
            'use_cookies' => 0, // a command line process has no response headers to send
        ], new NativeFileSessionHandler($this->directory)));
        if (null !== $id) {
            $session->setId($id);
        }
        $session->start();
        $this->id = $session->getId();

        return $session;
    }

    /** True when another request could lock the session file now. */
    private function lockIsFree(): bool
    {
        $handle = fopen($this->file(), 'c');
        self::assertIsResource($handle);
        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);

        return $free;
    }

    /** PAR-MAIL-01 */
    public function testSessionFileIsLockedWhileTheSessionIsOpenAndFreeAfterSave(): void
    {
        $session = $this->openSession();
        self::assertFalse($this->lockIsFree(), 'The control failed: an open session must hold the lock.');

        $session->save();
        self::assertTrue($this->lockIsFree());
    }

    /** PAR-MAIL-01 */
    public function testLockIsFreeWhileTheProbeRunsAndTheStartedMarkerIsAlreadyVisible(): void
    {
        $clock = new FixedClock();
        $state = new SessionShortTermState($this->openSession(), $clock);
        $seen = [];
        $probe = new ScriptedProbe(function () use (&$seen): ProbeResult {
            $seen = ['free' => $this->lockIsFree(), 'file' => (string) file_get_contents($this->file())];

            return new ProbeResult('250', '250 2.1.5 Ok');
        });

        (new MailboxChecker(new FakeVerifyCache(), $probe, $clock))->check('user@example.net', '', false, $state);

        self::assertTrue($seen['free'], 'Another request would have to wait for the session lock during the probe.');
        self::assertStringContainsString('s:16:"user@example.net"', $seen['file']);
        self::assertStringContainsString('s:4:"code";s:3:"001";', $seen['file'], 'Other requests must already see "check is running".');
    }

    /** PAR-MAIL-01 */
    public function testResultIsStoredAfterTheProbeThroughTheReopenedSession(): void
    {
        $clock = new FixedClock();
        $session = $this->openSession();
        $state = new SessionShortTermState($session, $clock);
        $probe = new ScriptedProbe(new ProbeResult('250', '250 2.1.5 Ok', '550'));

        (new MailboxChecker(new FakeVerifyCache(), $probe, $clock))->check('user@example.net', '', false, $state);
        $session->save();

        $nextRequest = new SessionShortTermState($this->openSession($this->id), $clock);
        self::assertEquals(
            new ShortTermResult($clock->timestamp() + MailboxChecker::RESULT_SECONDS, '250', '250 2.1.5 Ok', '550'),
            $nextRequest->result('user@example.net'),
        );
    }
}
