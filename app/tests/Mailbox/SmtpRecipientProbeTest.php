<?php

namespace App\Tests\Mailbox;

use App\Mailbox\MailboxAddress;
use App\Mailbox\MailHost;
use App\Mailbox\MailRoutes;
use App\Mailbox\SmtpRecipientProbe;
use App\Mailbox\Verdict;
use App\Tests\Mailbox\Support\FakeResolver;
use App\Tests\Mailbox\Support\RecordingLogger;
use App\Tests\Mailbox\Support\ScriptedChannel;
use App\Tests\Mailbox\Support\ScriptedConnector;
use App\Tests\Mailbox\Support\StepClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PAR-MAIL-04: the SMTP dialogue of the recipient probe, played against scripted servers.
 * The addresses below are documentation addresses; the scripted connector never touches a network.
 */
final class SmtpRecipientProbeTest extends TestCase
{
    private const MAIL_FROM = 'MAIL FROM:<redeemer@example.test>';
    private const CATCH_ALL_RCPT = 'RCPT TO:<inval-email.test-verify@example.net>';
    private const RECIPIENT_RCPT = 'RCPT TO:<user@example.net>';

    private RecordingLogger $logger;
    private StepClock $clock;

    protected function setUp(): void
    {
        $this->logger = new RecordingLogger();
        $this->clock = new StepClock();
    }

    /**
     * @param list<string> $catchAll reply lines to the made-up recipient
     * @param list<string> $recipient reply lines to the real recipient
     * @param list<string> $greeting lines the server sends on connect
     */
    private function server(array $catchAll, array $recipient, array $greeting = ['220 mx.example.net ESMTP ready']): ScriptedChannel
    {
        return new ScriptedChannel($greeting, [
            ['HELO example.test', ['250 mx.example.net']],
            [self::MAIL_FROM, ['250 2.1.0 Ok']],
            [self::CATCH_ALL_RCPT, $catchAll],
            ['RSET', ['250 2.0.0 Ok']],
            [self::MAIL_FROM, ['250 2.1.0 Ok']],
            [self::RECIPIENT_RCPT, $recipient],
            ['QUIT', []],
        ]);
    }

    /** @param list<MailHost> $hosts */
    private function probeWith(array $hosts, ScriptedConnector $connector, ?\Closure $trace = null, string $sender = 'redeemer@example.test'): Verdict
    {
        $probe = new SmtpRecipientProbe(new FakeResolver(MailRoutes::to($hosts)), $connector, $sender, $this->logger, $this->clock->now(...));

        return $probe->probe(self::address(), $trace);
    }

    private static function address(): MailboxAddress
    {
        return MailboxAddress::parse('user@example.net') ?? throw new \LogicException('Test address is invalid.');
    }

    private function single(ScriptedChannel $server): Verdict
    {
        return $this->probeWith([new MailHost('mx1.example.net', ['192.0.2.10'])], new ScriptedConnector(['192.0.2.10:25' => $server]));
    }

    public function testAcceptedRecipientFollowsTheLegacyDialogue(): void
    {
        $server = $this->server(['550 5.1.1 User unknown'], ['250 2.1.5 Ok']);
        $resolver = new FakeResolver(MailRoutes::to([new MailHost('mx1.example.net', ['192.0.2.10'])]));
        $connector = new ScriptedConnector(['192.0.2.10:25' => $server]);

        $result = (new SmtpRecipientProbe($resolver, $connector, 'redeemer@example.test', $this->logger, $this->clock->now(...)))->probe(self::address());

        self::assertEquals(new Verdict('250', '250 2.1.5 Ok', '550'), $result);
        self::assertSame(
            ['HELO example.test', self::MAIL_FROM, self::CATCH_ALL_RCPT, 'RSET', self::MAIL_FROM, self::RECIPIENT_RCPT, 'QUIT'],
            $server->written,
        );
        self::assertTrue($server->closed);
        self::assertSame(['example.net'], $resolver->requested);
        self::assertSame(['192.0.2.10:25'], $connector->attempts);
    }

    /** PAR-MAIL-02: ca = 250 marks a catch-all domain. */
    public function testCatchAllDomainIsReported(): void
    {
        $result = $this->single($this->server(['250 2.1.5 Ok'], ['250 2.1.5 Ok']));

        self::assertSame('250', $result->code);
        self::assertSame('250', $result->catchAll);
    }

    public function testRejectedRecipientKeepsTheReplyLine(): void
    {
        $result = $this->single($this->server(['550 5.1.1 User unknown'], ['550 5.1.1 <user@example.net>: Recipient address rejected']));

        self::assertEquals(new Verdict('550', '550 5.1.1 <user@example.net>: Recipient address rejected', '550'), $result);
    }

    public function testMultiLineGreetingAndRepliesAreJoined(): void
    {
        $server = $this->server(
            ['550 no'],
            ['550-5.1.1 The email account that you tried to reach does not exist. Please try', '550-5.1.1 double-checking the recipient address.', '550 5.1.1 Learn more later.'],
            ['220-mx.example.net ESMTP', '220-second banner line', '220 ready'],
        );

        $result = $this->single($server);

        self::assertSame('550', $result->code);
        self::assertSame('550 5.1.1 The email account that you tried to reach does not exist. Please try 5.1.1 double-checking the recipient address. 5.1.1 Learn more later.', $result->text);
    }

    /** @return iterable<string, array{string}> */
    public static function senderRejections(): iterable
    {
        yield '421 greylisting right after MAIL FROM' => ['421 4.7.0 Try again later, greylisted'];
        yield '550 sender rejected' => ['550 5.7.1 Sender rejected'];
    }

    #[DataProvider('senderRejections')]
    public function testRejectedSenderEndsTheDialogueWithoutCatchAllProbe(string $reply): void
    {
        $server = new ScriptedChannel(['220 mx.example.net ESMTP'], [
            ['HELO example.test', ['250 mx.example.net']],
            [self::MAIL_FROM, [$reply]],
            ['QUIT', []],
        ]);

        $result = $this->single($server);

        self::assertEquals(new Verdict(substr($reply, 0, 3), $reply, '0'), $result);
        self::assertSame(['HELO example.test', self::MAIL_FROM, 'QUIT'], $server->written);
    }

    public function testPort587IsTriedWhenPort25RefusesTheConnection(): void
    {
        $server = $this->server(['550 no'], ['250 2.1.5 Ok']);
        $connector = new ScriptedConnector(['192.0.2.10:587' => $server]);

        $result = $this->probeWith([new MailHost('mx1.example.net', ['192.0.2.10'])], $connector);

        self::assertSame('250', $result->code);
        self::assertSame(['192.0.2.10:25', '192.0.2.10:587'], $connector->attempts);
    }

    public function testPort587IsTriedWhenTheBannerOnPort25IsNot220(): void
    {
        $busy = new ScriptedChannel(['554 5.3.2 No service here']);
        $good = $this->server(['550 no'], ['250 2.1.5 Ok']);
        $connector = new ScriptedConnector(['192.0.2.10:25' => $busy, '192.0.2.10:587' => $good]);

        $result = $this->probeWith([new MailHost('mx1.example.net', ['192.0.2.10'])], $connector);

        self::assertSame('250', $result->code);
        self::assertTrue($busy->closed);
        self::assertSame([], $busy->written);
    }

    public function testNextAddressAndNextMailHostAreTriedInOrder(): void
    {
        $server = $this->server(['550 no'], ['250 2.1.5 Ok']);
        $connector = new ScriptedConnector(['192.0.2.30:25' => $server]);

        $result = $this->probeWith([
            new MailHost('mx1.example.net', ['192.0.2.10', '192.0.2.11']),
            new MailHost('mx2.example.net', ['192.0.2.30']),
        ], $connector);

        self::assertSame('250', $result->code);
        self::assertSame(['192.0.2.10:25', '192.0.2.10:587', '192.0.2.11:25', '192.0.2.11:587', '192.0.2.30:25'], $connector->attempts);
    }

    /** The probe dials IP literals only; it never hands a host name to the connector. */
    public function testConnectorOnlyReceivesIpLiterals(): void
    {
        $connector = new ScriptedConnector();

        $this->probeWith([new MailHost('mx1.example.net', ['192.0.2.10', '2001:4860:4860::8888'])], $connector);

        foreach ($connector->attempts as $attempt) {
            self::assertMatchesRegularExpression('/\A(?:\d{1,3}(?:\.\d{1,3}){3}|[0-9a-f:]+):(?:25|587)\z/', $attempt);
        }
    }

    public function testConnectAttemptsAreCappedAtSix(): void
    {
        $connector = new ScriptedConnector();

        $result = $this->probeWith([
            new MailHost('mx1.example.net', ['192.0.2.10', '192.0.2.11']),
            new MailHost('mx2.example.net', ['192.0.2.20', '192.0.2.21']),
            new MailHost('mx3.example.net', ['192.0.2.30', '192.0.2.31']),
        ], $connector);

        self::assertCount(6, $connector->attempts);
        self::assertSame('998', $result->code);
        self::assertSame('0', $result->catchAll);
        self::assertStringContainsString('connection refused', $result->text);
    }

    /** @return iterable<string, array{MailRoutes, string, string}> */
    public static function routeFailures(): iterable
    {
        yield 'no mail host' => [MailRoutes::noMailHost('MX records not found or an error occurred'), '994', 'MX records not found or an error occurred'];
        yield 'no dialable address' => [MailRoutes::noDialableAddress('no public address'), '996', 'no public address'];
    }

    #[DataProvider('routeFailures')]
    public function testRouteFailuresAreReportedWithoutAnyConnection(MailRoutes $routes, string $code, string $text): void
    {
        $connector = new ScriptedConnector();

        $result = (new SmtpRecipientProbe(new FakeResolver($routes), $connector, 'redeemer@example.test', $this->logger, $this->clock->now(...)))->probe(self::address());

        self::assertEquals(new Verdict($code, $text, '0'), $result);
        self::assertSame([], $connector->attempts);
    }

    public function testReplyThatIsNotSmtpEndsAs999AndKeepsTheCatchAllCode(): void
    {
        $server = new ScriptedChannel(['220 mx.example.net ESMTP'], [
            ['HELO example.test', ['250 mx.example.net']],
            [self::MAIL_FROM, ['250 2.1.0 Ok']],
            [self::CATCH_ALL_RCPT, ['554 5.7.1 Not today']],
            ['RSET', ['250 2.0.0 Ok']],
            [self::MAIL_FROM, ['250 2.1.0 Ok']],
            [self::RECIPIENT_RCPT, ['this is not an SMTP reply']],
            ['QUIT', []],
        ]);

        $result = $this->single($server);

        self::assertSame('999', $result->code);
        self::assertSame('554', $result->catchAll);
        self::assertStringStartsWith('failed: ', $result->text);
        self::assertStringContainsString('this is not an SMTP reply', $result->text);
    }

    /** @return iterable<string, array{ScriptedChannel}> */
    public static function oversizedReplies(): iterable
    {
        yield 'line over 512 octets' => [new ScriptedChannel(['220 ok'], [
            ['HELO example.test', ['250 '.str_repeat('x', 600)]],
            ['QUIT', []],
        ])];
        yield 'more than 32 lines' => [new ScriptedChannel(['220 ok'], [
            ['HELO example.test', [...array_fill(0, 40, '250-more'), '250 end']],
            ['QUIT', []],
        ])];
        yield 'codes differ within one reply' => [new ScriptedChannel(['220 ok'], [
            ['HELO example.test', ['250-first', '251 second']],
            ['QUIT', []],
        ])];
        yield 'more than 16 KiB in the session' => [new ScriptedChannel(
            [...array_fill(0, 29, '220-'.str_repeat('g', 495)), '220 done'],
            [['HELO example.test', [...array_fill(0, 5, '250-'.str_repeat('h', 495)), '250 end']], ['QUIT', []]],
        )];
    }

    /** A hostile or broken server cannot make the probe read without bound. */
    #[DataProvider('oversizedReplies')]
    public function testReplyLimitsAbortTheSession(ScriptedChannel $server): void
    {
        $result = $this->single($server);

        self::assertSame('999', $result->code);
        self::assertSame(['HELO example.test', 'QUIT'], $server->written);
        self::assertTrue($server->closed);
    }

    public function testGreetingThatBreaksTheLimitsCountsAsFailedAttempt(): void
    {
        $connector = new ScriptedConnector(['192.0.2.10:25' => new ScriptedChannel(['220-a', '221 b'])]);

        $result = $this->probeWith([new MailHost('mx1.example.net', ['192.0.2.10'])], $connector);

        self::assertSame('998', $result->code);
        self::assertSame(['192.0.2.10:25', '192.0.2.10:587'], $connector->attempts);
    }

    /** A server that answers slowly, line by line, cannot hold the probe for longer than the total limit. */
    public function testSlowDripRunsIntoTheTotalDeadline(): void
    {
        $server = new ScriptedChannel(['220 mx.example.net ESMTP'], [
            ['HELO example.test', ['250 mx.example.net']],
            [self::MAIL_FROM, ['250 2.1.0 Ok']],
            [self::CATCH_ALL_RCPT, ['550 no']],
            ['QUIT', []],
        ], $this->clock, 9.0);

        $result = $this->single($server);

        self::assertSame('999', $result->code);
        self::assertSame('0', $result->catchAll);
        self::assertSame(['HELO example.test', self::MAIL_FROM, self::CATCH_ALL_RCPT, 'QUIT'], $server->written);
    }

    public function testSingleReplyMayTakeAtMostTenSeconds(): void
    {
        $connector = new ScriptedConnector([
            '192.0.2.10:25' => new ScriptedChannel(['220 mx.example.net ESMTP'], [], $this->clock, 11.0),
            '192.0.2.10:587' => new ScriptedChannel(['220 mx.example.net ESMTP'], [], $this->clock, 11.0),
        ]);

        $result = $this->probeWith([new MailHost('mx1.example.net', ['192.0.2.10'])], $connector);

        self::assertSame('998', $result->code);
        self::assertStringContainsString('too slow', $result->text);
    }

    public function testGreetingWithinTheReadLimitIsAccepted(): void
    {
        $server = new ScriptedChannel(['220 mx.example.net ESMTP'], [
            ['HELO example.test', ['250 mx.example.net']],
            [self::MAIL_FROM, ['421 4.7.0 greylisted']],
            ['QUIT', []],
        ], $this->clock, 9.0);

        self::assertSame('421', $this->single($server)->code);
    }

    public function testOnlyRecipientProbeVerbsAreEverWritten(): void
    {
        $servers = [
            $this->server(['550 no'], ['250 ok']),
            $this->server(['250 ok'], ['550 no']),
            new ScriptedChannel(['220 ok'], [['HELO example.test', ['250 ok']], [self::MAIL_FROM, ['421 later']], ['QUIT', []]]),
        ];
        foreach ($servers as $server) {
            $this->single($server);
            foreach ($server->written as $command) {
                self::assertMatchesRegularExpression('/\A(?:HELO [a-z0-9.-]+|MAIL FROM:<[^<>\s]+>|RCPT TO:<[^<>\s]+>|RSET|QUIT)\z/', $command);
            }
        }
    }

    public function testTraceReceivesTheDialogueWithoutControlCharacters(): void
    {
        $server = $this->server(['550 no'], ["250 2.1.5 \e[31mOk"]);
        $trace = [];

        $this->probeWith(
            [new MailHost('mx1.example.net', ['192.0.2.10'])],
            new ScriptedConnector(['192.0.2.10:25' => $server]),
            static function (string $line) use (&$trace): void { // collects the trace lines
                $trace[] = $line;
            },
        );

        $dialogue = array_values(array_filter($trace, static fn (string $line): bool => str_starts_with($line, '> ') || str_starts_with($line, '< '))); // keeps sent and received lines
        self::assertSame('< 220 mx.example.net ESMTP ready', $dialogue[0]);
        self::assertSame('> HELO example.test', $dialogue[1]);
        self::assertContains('> '.self::RECIPIENT_RCPT, $dialogue);
        self::assertContains('< 250 2.1.5 [31mOk', $dialogue);
        self::assertStringNotContainsString("\e", implode("\n", $trace));
        self::assertContains('connect 192.0.2.10:25 (mx1.example.net)', $trace);
    }

    public function testOnlyDomainAndCodeAreLogged(): void
    {
        $this->single($this->server(['550 no'], ['550 5.1.1 secret reply text for user@example.net']));

        self::assertCount(1, $this->logger->records);
        [$level, $message, $context] = $this->logger->records[0];
        self::assertSame('info', $level);
        self::assertSame(['domain' => 'example.net', 'code' => '550'], $context);
        self::assertStringNotContainsString('secret', $message);
        self::assertStringNotContainsString('user@', $message);
    }

    public function testHeloNameIsTheDomainOfTheConfiguredSender(): void
    {
        $server = new ScriptedChannel(['220 ok'], [
            ['HELO sender.example.org', ['250 ok']],
            ['MAIL FROM:<noreply@sender.example.org>', ['421 later']],
            ['QUIT', []],
        ]);

        $result = $this->probeWith(
            [new MailHost('mx1.example.net', ['192.0.2.10'])],
            new ScriptedConnector(['192.0.2.10:25' => $server]),
            null,
            'noreply@sender.example.org',
        );

        self::assertSame('421', $result->code);
    }

    public function testSenderWithoutDomainIsAConfigurationError(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SmtpRecipientProbe(new FakeResolver(MailRoutes::noMailHost('x')), new ScriptedConnector(), 'no-domain', $this->logger);
    }

    public function testDnsMayTakeFifteenSecondsFromTheStartOfTheCheck(): void
    {
        $resolver = new FakeResolver(MailRoutes::noMailHost('none'));
        $start = $this->clock->now();

        (new SmtpRecipientProbe($resolver, new ScriptedConnector(), 'redeemer@example.test', $this->logger, $this->clock->now(...)))->probe(self::address());

        self::assertSame([$start + 15_000_000_000], $resolver->deadlines);
    }

    /** DNS that overruns its limit takes the time from the dialogue: the whole check ends 45 s after its start. */
    public function testSlowDnsShortensTheDialogue(): void
    {
        $server = new ScriptedChannel(['220 mx.example.net ESMTP'], [
            ['HELO example.test', ['250 mx.example.net']],
            [self::MAIL_FROM, ['250 2.1.0 Ok']],
            ['QUIT', []],
        ], $this->clock, 9.0);
        $resolver = new FakeResolver(MailRoutes::to([new MailHost('mx1.example.net', ['192.0.2.10'])]), $this->clock, 20.0);

        $result = (new SmtpRecipientProbe($resolver, new ScriptedConnector(['192.0.2.10:25' => $server]), 'redeemer@example.test', $this->logger, $this->clock->now(...)))->probe(self::address());

        self::assertSame('999', $result->code);
        // 25 s are left: the reply to MAIL FROM would come at 27 s. With the full 30 s, the catch-all probe would follow.
        self::assertSame(['HELO example.test', self::MAIL_FROM, 'QUIT'], $server->written);
    }

    public function testNoConnectionStartsWhenDnsUsedUpTheWholeCheck(): void
    {
        $connector = new ScriptedConnector();
        $resolver = new FakeResolver(MailRoutes::to([new MailHost('mx1.example.net', ['192.0.2.10'])]), $this->clock, 45.0);

        $result = (new SmtpRecipientProbe($resolver, $connector, 'redeemer@example.test', $this->logger, $this->clock->now(...)))->probe(self::address());

        self::assertSame('998', $result->code);
        self::assertStringContainsString('time limit', $result->text);
        self::assertSame([], $connector->attempts);
    }
}
