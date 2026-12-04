<?php

namespace App\Tests\Mailbox;

use App\Mailbox\ResultCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PAR-MAIL-02: which codes have the form of a mail server reply, and which codes the probe makes up itself. */
final class ResultCodeTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function serverReplies(): iterable
    {
        foreach (['250', '252', '421', '450', '503', '550', '554'] as $code) {
            yield $code => [$code];
        }
    }

    #[DataProvider('serverReplies')]
    public function testSmtpReplyCodesAreServerReplies(string $code): void
    {
        self::assertTrue(ResultCode::isServerReply($code));
    }

    /** @return iterable<string, array{string}> */
    public static function ownCodes(): iterable
    {
        foreach (['000', '001', '994', '996', '998', '999', '0', '', '600', '199', '25x'] as $code) {
            yield "'$code'" => [$code];
        }
    }

    #[DataProvider('ownCodes')]
    public function testOwnCodesAndOtherTextAreNoServerReplies(string $code): void
    {
        self::assertFalse(ResultCode::isServerReply($code));
    }

    public function testGreylistRepliesAreTheTemporaryRecipientFailures(): void
    {
        foreach (['450', '451', '452', '454'] as $code) {
            self::assertTrue(ResultCode::isGreylistReply($code), $code);
        }
        foreach (['421', '498', '550', '250'] as $code) {
            self::assertFalse(ResultCode::isGreylistReply($code), $code);
        }
    }
}
