<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeAborted;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeResult;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeRunnerInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\InProcessMimeRunner;
use Nowo\MailKitBundle\Mailbox\Value\BoundReason;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_fill;
use function array_map;
use function implode;
use function intdiv;
use function str_repeat;
use function str_replace;

/**
 * 2.15.0: why an IMAP message is bounded ({@see BoundReason}), one case per limit the parser and the sync enforce. The
 * reason is a fixed code: never message data.
 */
final class ImapBoundReasonTest extends TestCase
{
    public function testStableValues(): void
    {
        self::assertSame([
            'size_too_large', 'headers_too_large', 'header_field_too_large', 'too_many_addresses', 'part_headers_too_large',
            'too_many_parts', 'too_deep', 'nesting_too_large', 'parse_too_large', 'parse_timeout', 'parse_memory', 'parse_crashed',
        ], array_map(static fn (BoundReason $case): string => $case->value, BoundReason::cases()));
    }

    /**
     * @return iterable<string, array{0: BoundReason, 1: string}>
     */
    public static function structures(): iterable
    {
        $head = "Subject: crafted\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n";
        yield 'part without a blank line' => [BoundReason::PartHeadersTooLarge, $head . "--b\r\nContent-Type: text/plain\r\n" . str_repeat("a\r\n", ImapMessageParser::MAX_PART_HEADER_LINES + 1) . "--b--\r\n"];
        yield 'long part header' => [BoundReason::PartHeadersTooLarge, $head . "--b\r\n" . str_repeat("X-Pad: y\r\n", ImapMessageParser::MAX_PART_HEADER_LINES + 1) . "\r\nbody\r\n--b--\r\n"];
        yield 'wide part header' => [BoundReason::PartHeadersTooLarge, $head . "--b\r\nX-Pad: " . str_repeat('y', ImapMessageParser::MAX_PART_HEADER_BYTES) . "\r\n\r\nbody\r\n--b--\r\n"];
        yield 'lf-only without blank' => [BoundReason::PartHeadersTooLarge, str_replace("\r\n", "\n", $head . "--b\r\n" . str_repeat("a\r\n", ImapMessageParser::MAX_PART_HEADER_LINES + 1))];
        $wide = "--b\r\nContent-Type: text/plain\r\nX-Pad: " . str_repeat('p', 5000) . "\r\n\r\nx\r\n";
        yield 'all part headers together' => [BoundReason::PartHeadersTooLarge, "Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n" . str_repeat($wide, 60) . "--b--\r\n"];
        yield 'crafted fixture' => [BoundReason::PartHeadersTooLarge, ImapMessages::crafted()];
        yield 'too many parts' => [BoundReason::TooManyParts, $head . str_repeat("--b\r\nContent-Type: text/plain\r\n\r\nx\r\n", ImapMessageParser::MAX_MIME_PARTS) . "--b--\r\n"];
        yield 'markers mid-line' => [BoundReason::TooManyParts, $head . str_repeat('x--b', ImapMessageParser::MAX_MIME_PARTS + 1)];
        yield 'empty boundary' => [BoundReason::TooManyParts, "Subject: e\r\nContent-Type: multipart/mixed; boundary=;\r\n\r\n" . str_repeat("-- sig\r\n", ImapMessageParser::MAX_MIME_PARTS + 1)];
        $inner = str_repeat("--i\r\nContent-Type: text/plain\r\n\r\nx\r\n", 490);
        yield 'parts across levels' => [BoundReason::TooManyParts, "Content-Type: multipart/mixed; boundary=\"o\"\r\n\r\n--o\r\nContent-Type: multipart/mixed; boundary=\"i\"\r\n\r\n" . $inner . "--i--\r\n" . str_repeat("--o\r\nContent-Type: text/plain\r\n\r\ny\r\n", 20) . "--o--\r\n"];
        $nested = '';
        for ($depth = 0; $depth <= ImapMessageParser::MAX_MIME_DEPTH; ++$depth) {
            $nested .= "--b{$depth}\r\nContent-Type: multipart/mixed; boundary=\"b" . ($depth + 1) . "\"\r\n\r\n";
        }
        yield 'deep nesting' => [BoundReason::TooDeep, "Content-Type: multipart/mixed; boundary=\"b0\"\r\n\r\n" . $nested . "x\r\n"];
        $budget = "Subject: nested\r\nContent-Type: multipart/mixed; boundary=\"b0\"\r\n\r\n";
        for ($level = 0; $level < 7; ++$level) {
            $budget .= "--b{$level}\r\nContent-Type: multipart/mixed; boundary=\"b" . ($level + 1) . "\"\r\n\r\n";
        }
        $budget .= "--b7\r\nContent-Type: text/plain\r\n\r\n" . str_repeat(str_repeat('a', 78) . "\r\n", 4000) . "\r\n";
        for ($level = 7; $level >= 0; --$level) {
            $budget .= "--b{$level}--\r\n";
        }
        yield 'nested byte budget' => [BoundReason::NestingTooLarge, $budget];
        yield 'long top-level field' => [BoundReason::HeaderFieldTooLarge, "Subject: x\r\nTo: " . str_repeat("a@example.org,\r\n ", 1200) . "z@example.org\r\n\r\nbody\r\n"];
        yield 'long part field' => [BoundReason::HeaderFieldTooLarge, "Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nX-Long: " . str_repeat('v', ImapMessageParser::MAX_HEADER_FIELD_BYTES) . "\r\n\r\nx\r\n--b--\r\n"];
        yield 'one very long line' => [BoundReason::HeaderFieldTooLarge, 'X-Line: ' . str_repeat('v', ImapMessageParser::MAX_HEADER_FIELD_BYTES) . "\r\n\r\nbody\r\n"];
        $field = 'To: ' . implode(', ', array_fill(0, 600, 'a@example.org')) . "\r\n";
        yield 'addresses of all parts' => [BoundReason::TooManyAddresses, "Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n" . str_repeat("--b\r\nContent-Type: text/plain\r\n" . $field . "\r\nx\r\n", 4) . "--b--\r\n"];
        yield 'display-name words' => [BoundReason::TooManyAddresses, 'To: x' . str_repeat(' ', 5000) . "x <a@b.c>\r\n\r\nbody\r\n"];
    }

    #[DataProvider('structures')]
    public function testEachMimeBoundHasItsReason(BoundReason $expected, string $raw): void
    {
        self::assertSame($expected, ImapMessageParser::mimeBound($raw));
        self::assertFalse(ImapMessageParser::mimeBounded($raw));
        $parsed = (new ImapMessageParser())->parse($raw);
        self::assertFalse($parsed->bounded);
        self::assertSame($expected, $parsed->boundReason);
    }

    public function testHeaderSectionAndParseCap(): void
    {
        $over = "Subject: kept\r\nX-Pad: " . str_repeat('p', ImapMessageParser::MAX_MIME_HEADER_BYTES) . "\r\n\r\nbody";
        self::assertSame(BoundReason::HeadersTooLarge, (new ImapMessageParser())->parse($over)->boundReason);
        self::assertSame(BoundReason::HeadersTooLarge, (new ImapMessageParser())->parse($over, false)->boundReason);
        self::assertSame(BoundReason::HeadersTooLarge, ImapMessageParser::mimeBound($over), 'the pre-scan checks it too');
        // An LF-only header section just under the bound, over it once converted to CRLF.
        $lf = 'Subject: lf' . str_repeat("\nX-a: b", intdiv(ImapMessageParser::MAX_MIME_HEADER_BYTES - 20, 7)) . "\n\nbody\n";
        self::assertSame(BoundReason::HeadersTooLarge, ImapMessageParser::mimeBound($lf));
        self::assertSame(BoundReason::HeadersTooLarge, (new ImapMessageParser())->parse($lf)->boundReason);

        self::assertSame(BoundReason::ParseTooLarge, (new ImapMessageParser(null, 100))->parse(ImapMessages::rich())->boundReason);
        self::assertSame(BoundReason::ParseTooLarge, (new ImapMessageParser(null, 190, null, '-1'))->parse("Subject: s\n\n" . str_repeat("x\n", 60))->boundReason);
    }

    public function testParseStopsHaveTheirReason(): void
    {
        foreach ([ImapMimeAborted::TIME => BoundReason::ParseTimeout, ImapMimeAborted::MEMORY => BoundReason::ParseMemory, ImapMimeAborted::CRASH => BoundReason::ParseCrashed] as $reason => $expected) {
            $runner = new class($reason) implements ImapMimeRunnerInterface {
                public function __construct(private readonly string $reason)
                {
                }

                public function run(string $raw): ?ImapMimeResult
                {
                    throw new ImapMimeAborted('stopped', $this->reason);
                }
            };
            $parser = new ImapMessageParser($runner);
            $parsed = $parser->parse(ImapMessages::rich());
            self::assertFalse($parsed->bounded);
            self::assertSame($expected, $parsed->boundReason, $reason);
        }
    }

    public function testReadWholeMeansNoReason(): void
    {
        $parser = new ImapMessageParser();
        foreach ([ImapMessages::rich(), "Subject: plain\n\nbody\n", "Subject: only headers\r\n"] as $raw) {
            $parsed = $parser->parse($raw);
            self::assertTrue($parsed->bounded);
            self::assertNull($parsed->boundReason);
            self::assertNull(ImapMessageParser::mimeBound($raw));
        }
        self::assertNull($parser->parse(ImapMessages::rich(), false)->boundReason);
        // A body the library cannot read keeps the raw source: not bounded.
        $broken = (new ImapMessageParser(new InProcessMimeRunner(static fn (string $raw): never => throw new RuntimeException('unparsable'))))->parse("Subject: kept\r\n\r\nbody");
        self::assertTrue($broken->bounded);
        self::assertNull($broken->boundReason);
    }
}
