<?php

namespace App\Tests\Mailbox;

use App\Mailbox\MailboxAddress;
use App\Mailbox\MailboxStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PAR-MAIL-02 (000: falsches Format) and PAR-MAIL-04 (nothing but a plain mailbox reaches DNS or SMTP). */
final class MailboxAddressTest extends TestCase
{
    /** Builds an address with a 64-octet local part and domain labels within the 63-octet limit. */
    private static function addressOfLength(int $length): string
    {
        $address = str_repeat('l', 64).'@'.str_repeat('a', 63).'.'.str_repeat('b', 63).'.'.str_repeat('c', $length - 196).'.de';
        if (strlen($address) !== $length) {
            throw new \LogicException('Test data has the wrong length.');
        }

        return $address;
    }

    /** @return iterable<string, array{string, string}> address and its domain */
    public static function acceptedAddresses(): iterable
    {
        yield 'seed member' => ['testuser@example.test', 'example.test'];
        yield 'short' => ['a@b.co', 'b.co'];
        yield 'plus and dots' => ['first.last+tag@sub.example.org', 'sub.example.org'];
        yield 'apostrophe is valid atext' => ["o'brien@example.com", 'example.com'];
        yield 'punycode domain' => ['user@xn--mller-kva.example', 'xn--mller-kva.example'];
        yield 'upper case is kept' => ['User@Example.COM', 'Example.COM'];
        yield 'local part of 64' => [str_repeat('l', 64).'@example.com', 'example.com'];
        yield 'domain label of 63' => ['u@'.str_repeat('d', 63).'.example', str_repeat('d', 63).'.example'];
        yield 'total length of 254' => [self::addressOfLength(254), substr(self::addressOfLength(254), 65)];
    }

    #[DataProvider('acceptedAddresses')]
    public function testAcceptsPlainMailboxes(string $address, string $domain): void
    {
        $parsed = MailboxAddress::parse($address);

        self::assertNotNull($parsed);
        self::assertSame($address, $parsed->value);
        self::assertSame($domain, $parsed->domain);
    }

    /** @return iterable<string, array{string}> */
    public static function rejectedAddresses(): iterable
    {
        $cases = [
            'empty' => '', 'no at sign' => 'plain', 'no dot in domain' => 'a@localhost', 'no local part' => '@example.com',
            'no domain' => 'a@', 'two at signs' => 'a@b@example.com', 'space in local part' => 'a b@example.com',
            'space in domain' => 'a@exa mple.com', 'leading blank' => ' a@example.com', 'trailing blank' => 'a@example.com ',
            'trailing newline' => "a@example.com\n", 'smtp injection' => "a@example.com\r\nRCPT TO:<x@y.example>",
            'nul byte' => "a@example.com\0", 'tab' => "a\t@example.com", 'angle brackets inside' => 'a<b>@example.com',
            'angle brackets around' => '<a@example.com>', 'quoted local part' => '"quoted"@example.com',
            'quoted local part with space' => '"a b"@example.com', 'ipv4 literal' => 'a@[127.0.0.1]',
            'ipv6 literal' => 'a@[IPv6:::1]', 'bare ipv4 domain' => 'a@127.0.0.1', 'numeric top label' => 'a@123.456',
            'unicode local part' => 'müller@example.com', 'unicode domain' => 'a@münchen.de',
            'full-width letter' => 'ａ@example.com', 'consecutive dots' => 'a..b@example.com', 'leading dot' => '.a@example.com',
            'trailing dot in local part' => 'a.@example.com', 'hyphen leads label' => 'a@-example.com',
            'hyphen ends label' => 'a@example-.com', 'empty label' => 'a@example..com', 'trailing dot in domain' => 'a@example.com.',
            'local part of 65' => str_repeat('l', 65).'@example.com',
            'domain label of 64' => 'u@'.str_repeat('d', 64).'.example',
            'total length of 255' => self::addressOfLength(255),
        ];
        foreach ($cases as $name => $case) {
            yield $name => [$case];
        }
    }

    #[DataProvider('rejectedAddresses')]
    public function testRejectsEverythingThatIsNotAPlainMailbox(string $address): void
    {
        self::assertNull(MailboxAddress::parse($address));
    }

    /** PAR-MAIL-01: the JSON contract has fixed keys, order and string typing for the legacy JS. */
    public function testStatusKeepsKeyOrderAndTypes(): void
    {
        $status = new MailboxStatus('a@b.example', '001', true, 'Prüfung läuft...', 'f-4', '0');

        self::assertSame(
            ['mail' => 'a@b.example', 'code' => '001', 'formatvalidation' => true, 'verbose' => 'Prüfung läuft...', 'id' => 'f-4', 'ca' => '0'],
            $status->toArray(),
        );
        self::assertSame('{"mail":"a@b.example","code":"001","formatvalidation":true,"verbose":"Pr\u00fcfung l\u00e4uft...","id":"f-4","ca":"0"}', json_encode($status->toArray()));
    }
}
