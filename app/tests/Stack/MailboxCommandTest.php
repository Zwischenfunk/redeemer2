<?php

namespace App\Tests\Stack;

use App\Mailbox\DbalVerifyCache;
use App\Mailbox\Verdict;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * PAR-MAIL-06: `app:mailbox:verify` with the services of the container: the real database cache, the real DNS lookup
 * and the real SMTP probe. The stack has no route to the internet, and the addresses below end at the DNS lookup:
 * the reserved top-level domain `.invalid` has no mail host, so no mail server is ever contacted. Every test runs in a
 * transaction that is rolled back.
 */
final class MailboxCommandTest extends StackTestCase
{
    /**
     * @param array<string, string> $arguments
     *
     * @return array{answer: array<string, mixed>, stdout: string, stderr: string}
     */
    private function ask(array $arguments): array
    {
        // The command must run on the container (and database connection) that rollingBack() uses, or it cannot see the test's rows.
        self::getContainer();
        $tester = new CommandTester((new Application(self::$kernel))->find('app:mailbox:verify'));
        self::assertSame(0, $tester->execute($arguments, ['capture_stderr_separately' => true]));
        $answer = json_decode($tester->getDisplay(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return ['answer' => $answer, 'stdout' => $tester->getDisplay(), 'stderr' => $tester->getErrorOutput()];
    }

    private function storedCode(Connection $db, string $address): string|false
    {
        return $db->fetchOne('SELECT code FROM verify WHERE hash = ?', [md5($address)]);
    }

    public function testFreshDatabaseAnswerIsPrintedWithoutAnyProbe(): void
    {
        $this->rollingBack(function (Connection $db): void {
            (new DbalVerifyCache($db))->store('cli-cache@example.test', new Verdict('250', '250 2.1.5 Ok', '550'));
            $day = $db->fetchOne("SELECT to_char(last_checked, 'DD.MM.YYYY') FROM verify WHERE hash = ?", [md5('cli-cache@example.test')]);

            $result = $this->ask(['email' => 'cli-cache@example.test', 'id' => '5', 'debug' => '1']);

            self::assertSame(
                ['mail' => 'cli-cache@example.test', 'code' => '250', 'formatvalidation' => true, 'verbose' => $day.': 250 2.1.5 Ok', 'id' => '5', 'ca' => '550'],
                $result['answer'],
            );
            self::assertSame('', $result['stderr']);
        });
    }

    public function testUnknownMailHostIsAnswered994AndStored(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $result = $this->ask(['email' => 'nobody@nxdomain.invalid', 'id' => '9']);

            self::assertSame(['nobody@nxdomain.invalid', '994', true, '9', '0'], [$result['answer']['mail'], $result['answer']['code'], $result['answer']['formatvalidation'], $result['answer']['id'], $result['answer']['ca']]);
            self::assertSame(1, substr_count($result['stdout'], "\n"));
            self::assertSame('994', $this->storedCode($db, 'nobody@nxdomain.invalid'));
        });
    }

    public function testForcesmtpSkipsTheFreshDatabaseAnswer(): void
    {
        $this->rollingBack(function (Connection $db): void {
            (new DbalVerifyCache($db))->store('forced@nxdomain.invalid', new Verdict('250', '250 Ok', '0'));

            $cached = $this->ask(['email' => 'forced@nxdomain.invalid']);
            $forced = $this->ask(['email' => 'forced@nxdomain.invalid', 'id' => '', 'debug' => '0', 'forcesmtp' => '1']);

            self::assertSame('250', $cached['answer']['code']);
            self::assertSame('994', $forced['answer']['code']);
            self::assertSame('994', $this->storedCode($db, 'forced@nxdomain.invalid'));
        });
    }

    public function testFormatFailureIsAnsweredAndNeverStored(): void
    {
        $this->rollingBack(function (Connection $db): void {
            $before = $db->fetchOne('SELECT count(*) FROM verify');

            $result = $this->ask(['email' => 'not an address']);

            self::assertSame(['not an address', '000', false], [$result['answer']['mail'], $result['answer']['code'], $result['answer']['formatvalidation']]);
            self::assertSame($before, $db->fetchOne('SELECT count(*) FROM verify'));
        });
    }
}
