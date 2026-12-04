<?php

namespace App\Tests\Mailbox;

use App\Mailbox\SmtpChannel;
use App\Mailbox\SmtpFailure;
use App\Mailbox\SmtpReply;
use App\Mailbox\SmtpSession;
use App\Tests\Mailbox\Support\ScriptedChannel;
use App\Tests\Mailbox\Support\StepClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PAR-MAIL-04: the rules of one SMTP dialogue (command allow-list, reply parsing) without any probe logic. */
final class SmtpSessionTest extends TestCase
{
    private function session(SmtpChannel $channel): SmtpSession
    {
        $clock = new StepClock();

        return new SmtpSession($channel, $clock->now(...), $clock->now() + 30_000_000_000, static function (string $line): void {}); // trace is not under test
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenCommands(): iterable
    {
        yield 'DATA' => ['DATA'];
        yield 'BDAT' => ['BDAT 10 LAST'];
        yield 'VRFY' => ['VRFY user'];
        yield 'EXPN' => ['EXPN list'];
        yield 'AUTH' => ['AUTH LOGIN'];
        yield 'STARTTLS' => ['STARTTLS'];
        yield 'EHLO' => ['EHLO example.test'];
        yield 'MAIL FROM with parameters' => ['MAIL FROM:<a@example.test> SIZE=10'];
        yield 'second command behind a line break' => ["RCPT TO:<a@example.test>\r\nDATA"];
        yield 'line ending at the end' => ["QUIT\r\n"];
        yield 'NUL in the address' => ["RCPT TO:<a\0@example.test>"];
        yield 'angle bracket inside the address' => ['RCPT TO:<a<b@example.test>'];
        yield 'empty address' => ['RCPT TO:<>'];
        yield 'blank in HELO name' => ['HELO example test'];
        yield 'lower case verb' => ['quit'];
    }

    #[DataProvider('forbiddenCommands')]
    public function testCommandsOutsideTheAllowListAreNeverWritten(string $command): void
    {
        $channel = new ScriptedChannel(['220 ok']);

        try {
            $this->session($channel)->send($command);
            self::fail('The command was accepted.');
        } catch (\LogicException) {
            self::assertSame([], $channel->written);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function allowedCommands(): iterable
    {
        yield 'HELO' => ['HELO example.test'];
        yield 'MAIL FROM' => ['MAIL FROM:<redeemer@example.test>'];
        yield 'RCPT TO' => ['RCPT TO:<user+tag@example.net>'];
        yield 'RSET' => ['RSET'];
        yield 'QUIT' => ['QUIT'];
    }

    #[DataProvider('allowedCommands')]
    public function testAllowedCommandsAreWrittenUnchanged(string $command): void
    {
        $channel = new ScriptedChannel([], [[$command, []]]);

        $this->session($channel)->send($command);

        self::assertSame([$command], $channel->written);
    }

    /** @return iterable<string, array{string}> */
    public static function linesThatAreNotSmtp(): iterable
    {
        yield 'internal code 994' => ['994 spoofed'];
        yield 'code class 6' => ['600 x'];
        yield 'code class 1' => ['199 x'];
        yield 'two digits' => ['25 short'];
        yield 'four digits' => ['2500 long'];
        yield 'code glued to text' => ['250x text'];
        yield 'text only' => ['hello'];
        yield 'empty line' => [''];
    }

    #[DataProvider('linesThatAreNotSmtp')]
    public function testLinesThatAreNotSmtpAreRefused(string $line): void
    {
        $session = $this->session(new ScriptedChannel([$line]));

        $this->expectException(SmtpFailure::class);

        $session->reply();
    }

    public function testCodeOnlyLinesAreEmptyReplyLines(): void
    {
        $session = $this->session(new ScriptedChannel(['250-', '250 ok', '250']));

        self::assertEquals(new SmtpReply('250', ['', 'ok']), $session->reply());
        self::assertEquals(new SmtpReply('250', ['']), $session->reply());
    }

    public function testEndClosesTheChannelEvenWhenTheConnectionIsGone(): void
    {
        $channel = new class implements SmtpChannel {
            public bool $closed = false;

            public function readLine(int $deadlineNs): string
            {
                throw new SmtpFailure('gone');
            }

            public function writeLine(string $command): void
            {
                throw new SmtpFailure('gone');
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $this->session($channel)->end();

        self::assertTrue($channel->closed);
    }
}
