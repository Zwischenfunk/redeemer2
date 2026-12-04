<?php

namespace App\Tests\Mailbox;

use App\Command\VerifyMailboxCommand;
use App\Mailbox\CachedVerdict;
use App\Mailbox\MailboxChecker;
use App\Mailbox\Verdict;
use App\Tests\Mailbox\Support\FakeVerifyCache;
use App\Tests\Mailbox\Support\FixedClock;
use App\Tests\Mailbox\Support\ScriptedProbe;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * PAR-MAIL-06 / PAR-EXT-06: `app:mailbox:verify` with a scripted probe and an in-memory cache.
 * The real wiring (container, database, DNS) is checked in tests/Stack/MailboxCommandTest.php.
 */
final class VerifyMailboxCommandTest extends TestCase
{
    private FakeVerifyCache $cache;
    private ScriptedProbe $probe;
    private VerifyMailboxCommand $command;

    /** @param list<string> $trace */
    private function prepare(Verdict $answer = new Verdict('250', '250 2.1.5 Ok'), array $trace = []): void
    {
        $this->cache = new FakeVerifyCache();
        $this->probe = new ScriptedProbe($answer, null, $trace);
        $this->command = new VerifyMailboxCommand(new MailboxChecker($this->cache, $this->probe, new FixedClock()));
    }

    /** @param array<string, string> $arguments */
    private function invoke(array $arguments): CommandTester
    {
        $tester = new CommandTester($this->command);
        $tester->execute($arguments, ['capture_stderr_separately' => true]);

        return $tester;
    }

    public function testPrintsExactlyOneJsonLineWithTheKeysOfTheBrowserAnswer(): void
    {
        $this->prepare();

        $tester = $this->invoke(['email' => 'info@example.test', 'id' => '12']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('{"mail":"info@example.test","code":"250","formatvalidation":true,"verbose":"250 2.1.5 Ok","id":"12","ca":"0"}'."\n", $tester->getDisplay());
        self::assertSame('', $tester->getErrorOutput());
        self::assertSame(['info@example.test'], $this->probe->probed);
        self::assertSame([['info@example.test', '250', '0', '250 2.1.5 Ok']], $this->cache->stored);
    }

    /** The JSON line stays exactly the legacy field set, so the help names the version of the status contract. */
    public function testHelpNamesTheStatusContractVersion(): void
    {
        $this->prepare();

        self::assertStringContainsString('status contract 2', $this->command->getHelp());
    }

    public function testTheIdIsOptionalAndEmptyByDefault(): void
    {
        $this->prepare();

        $answer = json_decode($this->invoke(['email' => 'info@example.test'])->getDisplay(), true);

        self::assertSame('', $answer['id']);
    }

    public function testFormatFailureIsAnAnswerAndNotAnError(): void
    {
        $this->prepare();

        $tester = $this->invoke(['email' => 'not an address', 'id' => '7']);

        self::assertSame(0, $tester->getStatusCode());
        self::assertSame('{"mail":"not an address","code":"000","formatvalidation":false,"verbose":"falsches E-Mail Format","id":"7","ca":"0"}'."\n", $tester->getDisplay());
        self::assertSame([], $this->probe->probed);
        self::assertSame([], $this->cache->stored);
    }

    public function testEveryProbeOutcomeEndsWithExitCodeZero(): void
    {
        foreach ([new Verdict('550', '550 5.1.1 unknown'), new Verdict('994', 'MX records not found or an error occurred'), new Verdict('999', 'connection lost')] as $answer) {
            $this->prepare($answer);

            $tester = $this->invoke(['email' => 'info@example.test']);

            self::assertSame(0, $tester->getStatusCode(), $answer->code);
            self::assertSame($answer->code, json_decode($tester->getDisplay(), true)['code']);
        }
    }

    public function testTheDialogueGoesVerbatimToStderrWhenDebugIsOne(): void
    {
        $this->prepare(trace: ['> RCPT TO:<info@example.test>', '< 250 <info>2.1.5 Ok</info>']);

        $tester = $this->invoke(['email' => 'info@example.test', 'id' => '1', 'debug' => '1']);

        self::assertSame("> RCPT TO:<info@example.test>\n< 250 <info>2.1.5 Ok</info>\n", $tester->getErrorOutput());
        self::assertSame(1, substr_count($tester->getDisplay(), "\n"), 'stdout holds the JSON line only');
        self::assertSame('250', json_decode($tester->getDisplay(), true)['code']);
    }

    public function testNothingGoesToStderrWithoutDebug(): void
    {
        $this->prepare(trace: ['> RCPT TO:<info@example.test>']);

        self::assertSame('', $this->invoke(['email' => 'info@example.test'])->getErrorOutput());
        self::assertSame(['info@example.test'], $this->probe->probed);
    }

    public function testOnlyTheDigitOneTurnsDebugOn(): void
    {
        foreach (['true', 'yes', '2', '0', ''] as $value) {
            $this->prepare(trace: ['> NOOP']);

            $tester = $this->invoke(['email' => 'info@example.test', 'id' => '', 'debug' => $value]);

            self::assertSame('', $tester->getErrorOutput(), $value);
            self::assertSame(['info@example.test'], $this->probe->probed, 'the probe ran, so a trace would have been printed');
        }
    }

    public function testOnlyTheDigitOneForcesTheProbe(): void
    {
        foreach (['true', 'yes', '2', '0', ''] as $value) {
            $this->prepare();
            $this->cache->put('info@example.test', new CachedVerdict(new Verdict('250', '250 Ok', '0'), '01.03.2026', 60));

            $this->invoke(['email' => 'info@example.test', 'id' => '', 'debug' => '0', 'forcesmtp' => $value]);

            self::assertSame([], $this->probe->probed, $value);
        }
    }

    public function testFreshDatabaseAnswerIsUsedUntilForcesmtpIsOne(): void
    {
        $this->prepare(new Verdict('550', '550 5.1.1 unknown'));
        $this->cache->put('info@example.test', new CachedVerdict(new Verdict('250', '250 Ok', '0'), '01.03.2026', 60));

        $cached = json_decode($this->invoke(['email' => 'info@example.test'])->getDisplay(), true);
        $forced = json_decode($this->invoke(['email' => 'info@example.test', 'id' => '', 'debug' => '0', 'forcesmtp' => '1'])->getDisplay(), true);

        self::assertSame(['250', '01.03.2026: 250 Ok'], [$cached['code'], $cached['verbose']]);
        self::assertSame(['550', '550 5.1.1 unknown'], [$forced['code'], $forced['verbose']]);
        self::assertSame(['info@example.test'], $this->probe->probed);
    }

    public function testMissingAddressIsAUsageError(): void
    {
        $this->prepare();
        $application = new Application();
        $application->setAutoExit(false);
        $application->addCommand($this->command);

        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => 'app:mailbox:verify'], ['capture_stderr_separately' => true]);

        self::assertNotSame(0, $status);
        self::assertStringContainsString('Not enough arguments', $tester->getErrorOutput());
        self::assertSame('', $tester->getDisplay());
        self::assertSame([], $this->probe->probed);
    }
}
