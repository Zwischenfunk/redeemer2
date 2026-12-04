<?php

namespace App\Tests\Mailbox;

use App\Mailbox\ReplyText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** PAR-MAIL-04: text that a mail server controls must be harmless before it is stored, logged, printed or shown. */
final class ReplyTextTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function dirtyText(): iterable
    {
        yield 'plain text stays' => ['250 2.1.5 Ok', '250 2.1.5 Ok'];
        yield 'terminal escape sequence loses its escape' => ["250 \e[31mred\e[0m", '250 [31mred[0m'];
        yield 'line breaks' => ["550 first\r\nsecond\nthird\rfourth", '550 firstsecondthirdfourth'];
        yield 'NUL and bell' => ["550 a\0b\x07c", '550 abc'];
        yield 'tab' => ["550 a\tb", '550 ab'];
        yield 'bidi override' => ["550 \u{202E}reversed", '550 reversed'];
        yield 'zero width space' => ["550 a\u{200B}b", '550 ab'];
        yield 'unicode line separator' => ["550 a\u{2028}b\u{2029}c", '550 abc'];
        yield 'umlauts stay' => ['550 Postfach für Müller existiert nicht', '550 Postfach für Müller existiert nicht'];
        yield 'invalid UTF-8 falls back to printable ASCII' => ["550 caf\xE9 \xFF\xFEok\x01", '550 caf ok'];
    }

    #[DataProvider('dirtyText')]
    public function testCleanRemovesWhatCanHarmAConsumer(string $dirty, string $expected): void
    {
        self::assertSame($expected, ReplyText::clean($dirty));
        self::assertTrue(mb_check_encoding(ReplyText::clean($dirty), 'UTF-8'), 'The result must be valid UTF-8 so that json_encode never fails.');
    }

    public function testLimitCutsAfterThreeHundredCharactersNotBytes(): void
    {
        $text = str_repeat('ü', 400);

        self::assertSame(str_repeat('ü', 300), ReplyText::limit($text));
        self::assertSame('abc', ReplyText::limit('abcdef', 3));
        self::assertSame('short', ReplyText::limit('short'));
    }
}
