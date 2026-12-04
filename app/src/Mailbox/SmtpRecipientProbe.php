<?php

namespace App\Mailbox;

use Psr\Log\LoggerInterface;

/**
 * Asks the mail host of a recipient whether it accepts the recipient, the way the legacy verifier did:
 * greeting, HELO, MAIL FROM, a made-up recipient (to spot catch-all domains), RSET, MAIL FROM, the real recipient, QUIT.
 * It never sends a message. The caps and time limits below keep one probe small and short, whatever a server does.
 */
final class SmtpRecipientProbe implements RecipientProbe
{
    /** Ports per address: the MX port first, then submission, which some hosts answer when port 25 is closed. */
    private const PORTS = [25, 587];

    /** Connection attempts per probe over all hosts, addresses and ports. */
    private const MAX_CONNECTS = 6;

    private const CONNECT_SECONDS = 5.0;

    /** Time for the DNS lookups, from the start of the check. */
    public const DNS_SECONDS = 15.0;

    /** Time for all connection attempts and the dialogue together, after the DNS lookups. */
    public const SMTP_SECONDS = 30.0;

    /**
     * Hard limit for the whole check, from its start: DNS and SMTP together. DNS that overruns its own limit takes
     * the time from SMTP. {@see MailboxChecker::PENDING_SECONDS} must stay longer than this.
     */
    public const CHECK_SECONDS = self::DNS_SECONDS + self::SMTP_SECONDS;

    /** Local part of the made-up recipient. A host that accepts it accepts every recipient (catch-all). */
    private const CATCH_ALL_LOCAL_PART = 'inval-email.test-verify';

    /** Replies to MAIL FROM that end the probe: 421 (service busy, often greylisting) and 550 (sender refused). */
    private const SENDER_REFUSED = ['421', '550'];

    private readonly string $sender;

    private readonly string $heloName;

    private readonly \Closure $monotonicNs;

    /**
     * @param string $sender plain e-mail address for MAIL FROM; its domain is the name sent in HELO
     * @param \Closure(): int|null $monotonicNs monotonic clock in nanoseconds; tests replace it
     */
    public function __construct(
        private readonly MxResolver $resolver,
        private readonly SmtpConnector $connector,
        string $sender,
        private readonly LoggerInterface $logger,
        ?\Closure $monotonicNs = null,
    ) {
        $address = MailboxAddress::parse($sender) ?? throw new \InvalidArgumentException('The probe sender must be a plain e-mail address.');
        $this->sender = $address->value;
        $this->heloName = $address->domain;
        $this->monotonicNs = $monotonicNs ?? Nanoseconds::now(...);
    }

    public function probe(MailboxAddress $address, ?\Closure $trace = null): Verdict
    {
        $emit = null === $trace
            ? static function (string $line): void {} // nobody listens
            : static function (string $line) use ($trace): void { // listeners only see clean lines
                $trace(ReplyText::clean($line));
            };
        $result = $this->run($address, $emit);
        $this->logger->info('Mailbox probe finished', ['domain' => $address->domain, 'code' => $result->code]);

        return $result;
    }

    /** @param \Closure(string): void $emit */
    private function run(MailboxAddress $address, \Closure $emit): Verdict
    {
        $startNs = ($this->monotonicNs)();
        $routes = $this->resolver->resolve($address->domain, $startNs + Nanoseconds::fromSeconds(self::DNS_SECONDS));
        if ($routes->failed()) {
            return new Verdict($routes->failureCode, ReplyText::clean($routes->failureText));
        }

        $deadlineNs = min(
            ($this->monotonicNs)() + Nanoseconds::fromSeconds(self::SMTP_SECONDS),
            $startNs + Nanoseconds::fromSeconds(self::CHECK_SECONDS),
        );
        $reason = 'no mail host could be tried';
        $connects = 0;
        foreach (self::targets($routes) as [$host, $ip, $port]) {
            $remainingNs = $deadlineNs - ($this->monotonicNs)();
            if ($remainingNs <= 0) {
                $reason = 'the time limit was reached';
                break;
            }
            if (++$connects > self::MAX_CONNECTS) {
                break;
            }
            $emit(sprintf('connect %s:%d (%s)', $ip, $port, $host->name));
            try {
                $session = $this->greeted($ip, $port, $remainingNs, $deadlineNs, $emit);
            } catch (SmtpFailure $failure) {
                $reason = $failure->getMessage();
                $emit('failed: '.$reason);
                continue;
            }

            return $this->dialogue($session, $address);
        }

        return new Verdict(ResultCode::CONNECT_FAILED, ReplyText::clean('All connection attempts failed: '.$reason));
    }

    /** @return \Generator<int, array{MailHost, string, int}> host, address and port to try, in dial order */
    private static function targets(MailRoutes $routes): \Generator
    {
        foreach (array_slice($routes->hosts, 0, MailRoutes::MAX_HOSTS) as $host) {
            foreach (array_slice($host->ips, 0, MailRoutes::MAX_ADDRESSES_PER_HOST) as $ip) {
                foreach (self::PORTS as $port) {
                    yield [$host, $ip, $port];
                }
            }
        }
    }

    /**
     * @param \Closure(string): void $emit
     *
     * @throws SmtpFailure when the connection fails or the server does not greet with 220
     */
    private function greeted(string $ip, int $port, int $remainingNs, int $deadlineNs, \Closure $emit): SmtpSession
    {
        $channel = $this->connector->connect($ip, $port, min(self::CONNECT_SECONDS, Nanoseconds::toSeconds($remainingNs)));
        $session = new SmtpSession($channel, $this->monotonicNs, $deadlineNs, $emit);
        try {
            $greeting = $session->reply();
            if ('220' !== $greeting->code) {
                throw new SmtpFailure('the server did not greet with 220: '.ReplyText::limit($greeting->line(), 80));
            }
        } catch (SmtpFailure $failure) {
            $channel->close();
            throw $failure;
        }

        return $session;
    }

    private function dialogue(SmtpSession $session, MailboxAddress $address): Verdict
    {
        $catchAll = ResultCode::CATCH_ALL_NOT_PROBED;
        try {
            // The legacy verifier read the replies to HELO, RSET and the second MAIL FROM but never looked at them.
            $session->send('HELO '.$this->heloName);
            $session->reply();
            $session->send('MAIL FROM:<'.$this->sender.'>');
            $sender = $session->reply();
            if (in_array($sender->code, self::SENDER_REFUSED, true)) {
                return $this->result($sender, ResultCode::CATCH_ALL_NOT_PROBED);
            }

            $session->send('RCPT TO:<'.self::CATCH_ALL_LOCAL_PART.'@'.$address->domain.'>');
            $catchAll = $session->reply()->code;
            $session->send('RSET');
            $session->reply();
            $session->send('MAIL FROM:<'.$this->sender.'>');
            $session->reply();
            $session->send('RCPT TO:<'.$address->value.'>');

            return $this->result($session->reply(), $catchAll);
        } catch (SmtpFailure $failure) {
            return new Verdict(ResultCode::DIALOGUE_FAILED, ReplyText::clean('failed: '.$failure->getMessage()), $catchAll);
        } finally {
            $session->end();
        }
    }

    private function result(SmtpReply $reply, string $catchAll): Verdict
    {
        return new Verdict($reply->code, ReplyText::clean($reply->line()), $catchAll);
    }
}
