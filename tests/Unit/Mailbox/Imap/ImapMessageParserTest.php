<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Mailbox\Imap\ImapParsedAttachment;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeAborted;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeResult;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeRunnerInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\ImapMimeUnavailable;
use Nowo\MailKitBundle\Mailbox\Imap\Mime\InProcessMimeRunner;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use Nowo\MailKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

use function array_fill;
use function bin2hex;
use function dirname;
use function function_exists;
use function implode;
use function json_decode;
use function mb_check_encoding;
use function proc_close;
use function proc_open;
use function str_repeat;
use function str_replace;
use function stream_get_contents;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * 2.12.0 MIME parsing of IMAP messages: bounded unfolded headers, address lists (groups, quotes, comments, encoded
 * words), bodies and attachments through the offline parser, headers-only reads, broken input.
 */
final class ImapMessageParserTest extends TestCase
{
    public function testARichMessage(): void
    {
        $parsed = (new ImapMessageParser())->parse(ImapMessages::rich());
        self::assertSame('<root@example.org> <parent@example.org>', $parsed->header('references'));
        self::assertNull($parsed->header('x-missing'));
        self::assertSame('Plain body', $parsed->text);
        self::assertStringContainsString('<b>rich</b>', (string) $parsed->html);
        self::assertCount(2, $parsed->attachments);
        self::assertSame('logo.png', $parsed->attachments[0]->filename);
        self::assertSame('image/png', $parsed->attachments[0]->contentType);
        self::assertTrue($parsed->attachments[0]->inline);
        self::assertSame('logo@example.org', $parsed->attachments[0]->contentId);
        self::assertSame("%PDF-1.4\n% fake\n", $parsed->attachments[1]->content);
        self::assertFalse($parsed->attachments[1]->inline);
        self::assertNull($parsed->attachments[1]->contentId);
    }

    /**
     * A header section over MAX_MIME_HEADER_BYTES is cut before it is read: the first fields are kept and the message
     * is handled like an oversized one, under a 128 MB memory_limit.
     *
     * @return iterable<string, array{0: string, 1: int}>
     */
    public static function hugeHeaderSections(): iterable
    {
        yield 'no blank line' => ['no-blank-line', 0];
        yield 'valid fields, then a blank line and a body' => ['fields-then-body', ImapMessageParser::MAX_HEADERS - 1];
    }

    #[DataProvider('hugeHeaderSections')]
    public function testAHugeHeaderSectionIsCutBeforeItIsRead(string $shape, int $fields): void
    {
        if (!function_exists('proc_open')) {
            self::markTestSkipped('proc_open() is disabled.');
        }
        // @phpstan-ignore frankenphp.classic.noUnlimitedIoTimeout (a test child that ends by itself)
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', dirname(__DIR__, 3) . '/Support/Imap/children/huge-header.php', $shape],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $err . $out);
        $result = json_decode($out, true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertFalse($result['bounded'], 'delivered like an oversized message');
        self::assertFalse($result['headersOnly']);
        self::assertSame('first', $result['subject']);
        self::assertNull($result['text']);
        self::assertSame($fields, $result['fields']);
    }

    public function testHeaderSectionsAreReadWithinTheirBound(): void
    {
        $parser = new ImapMessageParser();
        $over   = "Subject: kept\r\nX-Pad: " . str_repeat('p', ImapMessageParser::MAX_MIME_HEADER_BYTES) . "\r\n\r\nbody";
        $parsed = $parser->parse($over);
        self::assertFalse($parsed->bounded);
        self::assertSame('kept', $parsed->header('subject'));
        self::assertNull($parsed->header('x-pad'), 'a field cut by the bound is dropped whole');
        self::assertNull($parsed->text);
        self::assertSame([], ImapMessageParser::headers(str_repeat('x', ImapMessageParser::MAX_MIME_HEADER_BYTES + 1)));
        self::assertTrue($parser->parse("Subject: small\r\n\r\nbody")->bounded);
        self::assertTrue($parser->parse("Subject: small\r\n", false)->bounded);
    }

    public function testHeadersOnlyAndBrokenInput(): void
    {
        $parser = new ImapMessageParser();
        $only   = $parser->parse(ImapMessages::rich(), false);
        self::assertNull($only->text);
        self::assertSame([], $only->attachments);
        self::assertSame('rich@example.org', trim((string) $only->header('message-id'), '<>'));

        $noBody = $parser->parse("Subject: only headers\r\nX-Bad Name: dropped\r\n: no name\r\nno colon line");
        self::assertSame(['subject' => ['only headers']], $noBody->headers);
        self::assertNull($noBody->html);

        $broken = (new ImapMessageParser(new InProcessMimeRunner(static fn (string $raw): never => throw new RuntimeException('unparsable'))))->parse("Subject: kept\r\n\r\nbody");
        self::assertTrue($broken->bounded, 'unreadable, not aborted: the raw source is kept');
        self::assertSame('kept', $broken->header('subject'));
        self::assertNull($broken->text, 'a body the MIME parser rejects is dropped, the headers are kept');

        $lf = $parser->parse("Subject: lf\n\nbody\n");
        self::assertSame('lf', $lf->header('subject'));

        $html = $parser->parse("Subject: x\r\nContent-Type: text/html; charset=iso-8859-1\r\n\r\n<p>caf\xE9</p>\r\n");
        self::assertSame('<p>café</p>', trim((string) $html->html));

        $huge = ImapMessageParser::headers('X-Big: ' . str_repeat('a', ImapMessageParser::MAX_HEADER_BYTES + 1) . "\r\nSubject: kept");
        self::assertSame(['subject' => ['kept']], $huge);
        $many = '';
        for ($i = 0; $i < ImapMessageParser::MAX_HEADERS + 5; ++$i) {
            $many .= "X-N: {$i}\r\n";
        }
        self::assertCount(ImapMessageParser::MAX_HEADERS, ImapMessageParser::headers($many)['x-n']);
    }

    public function testAddressLists(): void
    {
        self::assertSame([], ImapMessageParser::addresses(null));
        self::assertSame([], ImapMessageParser::addresses(''));
        self::assertSame([
            ['address' => 'alpha@example.org', 'name' => null],
            ['address' => 'beta@example.org', 'name' => 'Beta, "B"'],
            ['address' => 'gamma@example.org', 'name' => 'Gämma'],
            ['address' => 'delta@example.org', 'name' => null],
        ], ImapMessageParser::addresses('Team: alpha@example.org, "Beta, \"B\"" <beta@example.org>; =?UTF-8?Q?G=C3=A4mma?= <gamma@example.org>, delta@example.org (Delta (nested))'));
        self::assertSame([], ImapMessageParser::addresses('undisclosed-recipients:;'));
        self::assertSame([], ImapMessageParser::addresses('not an address, <spaced name@example.org>, "x" <>'));
        self::assertSame([['address' => 'open@example.org', 'name' => null]], ImapMessageParser::addresses('<open@example.org'));
        self::assertSame("caf\u{e9}", ImapMessageParser::decode('=?ISO-8859-1?Q?caf=E9?='));
        self::assertSame('plain', ImapMessageParser::decode('plain'));
        $bad = ImapMessageParser::decode("bad\xFF");
        self::assertStringStartsWith('bad', $bad);
        self::assertTrue(mb_check_encoding($bad, 'UTF-8'));
        $list = '';
        for ($i = 0; $i < ImapMessageParser::MAX_ADDRESSES + 3; ++$i) {
            $list .= "a{$i}@example.org,";
        }
        self::assertCount(ImapMessageParser::MAX_ADDRESSES, ImapMessageParser::addresses($list));
    }

    public function testAttachmentBounds(): void
    {
        $parts = '';
        for ($i = 0; $i < ImapMessageParser::MAX_ATTACHMENTS + 2; ++$i) {
            $parts .= "--b\r\nContent-Type: text/csv; name=\"f{$i}.csv\"\r\nContent-Disposition: attachment; filename=\"f{$i}.csv\"\r\n\r\na,b\r\n";
        }
        $raw    = "Subject: many\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nbody\r\n" . $parts . "--b--\r\n";
        $parsed = (new ImapMessageParser())->parse($raw);
        self::assertCount(ImapMessageParser::MAX_ATTACHMENTS, $parsed->attachments);
        self::assertSame('text/csv', $parsed->attachments[0]->contentType);

        $inline = "Subject: cid\r\nMIME-Version: 1.0\r\nContent-Type: multipart/related; boundary=\"r\"\r\n\r\n--r\r\nContent-Type: text/html\r\n\r\n<img src=\"cid:a@b\">\r\n--r\r\nContent-Type: image/gif\r\nContent-ID: <a@b>\r\nContent-Transfer-Encoding: base64\r\n\r\nR0lGODlh\r\n--r--\r\n";
        $part   = (new ImapMessageParser())->parse($inline)->attachments[0] ?? null;
        self::assertNotNull($part);
        self::assertTrue($part->inline, 'a Content-ID without disposition is inline');
    }

    public function testMimeStructuresOverTheBoundsAreNotParsed(): void
    {
        // Audit ZLD-H-1: crafted structures that make the MIME library quadratic or deep are refused in linear time
        // (the bounds are asserted, not the wall clock).
        $head = "Subject: crafted\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n";
        self::assertTrue(ImapMessageParser::mimeBounded(ImapMessages::rich()));
        self::assertTrue(ImapMessageParser::mimeBounded("Subject: plain\n\nbody\n"));
        self::assertTrue(ImapMessageParser::mimeBounded($head . "--b\r\n\r\nempty header\r\n--b\r\n--b--\r\n"));

        $cases = [
            'part without a blank line' => $head . "--b\r\nContent-Type: text/plain\r\n" . str_repeat("a\r\n", ImapMessageParser::MAX_PART_HEADER_LINES + 1) . "--b--\r\n",
            'long part header'          => $head . "--b\r\n" . str_repeat("X-Pad: y\r\n", ImapMessageParser::MAX_PART_HEADER_LINES + 1) . "\r\nbody\r\n--b--\r\n",
            'wide part header'          => $head . "--b\r\nX-Pad: " . str_repeat('y', ImapMessageParser::MAX_PART_HEADER_BYTES) . "\r\n\r\nbody\r\n--b--\r\n",
            'too many parts'            => $head . str_repeat("--b\r\nContent-Type: text/plain\r\n\r\nx\r\n", ImapMessageParser::MAX_MIME_PARTS) . "--b--\r\n",
            'markers mid-line'          => $head . str_repeat('x--b', ImapMessageParser::MAX_MIME_PARTS + 1),
            'empty boundary'            => "Subject: e\r\nContent-Type: multipart/mixed; boundary=;\r\n\r\n" . str_repeat("-- sig\r\n", ImapMessageParser::MAX_MIME_PARTS + 1),
            'long top-level header'     => 'X-Pad: ' . str_repeat('h', ImapMessageParser::MAX_MIME_HEADER_BYTES) . "\r\nContent-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\n\r\nx\r\n--b--\r\n",
            'lf-only without blank'     => str_replace("\r\n", "\n", $head . "--b\r\n" . str_repeat("a\r\n", ImapMessageParser::MAX_PART_HEADER_LINES + 1)),
        ];
        $nested = '';
        for ($depth = 0; $depth <= ImapMessageParser::MAX_MIME_DEPTH; ++$depth) {
            $nested .= "--b{$depth}\r\nContent-Type: multipart/mixed; boundary=\"b" . ($depth + 1) . "\"\r\n\r\n";
        }
        $cases['deep nesting'] = "Content-Type: multipart/mixed; boundary=\"b0\"\r\n\r\n" . $nested . "x\r\n";
        $parser                = new ImapMessageParser();
        foreach ($cases as $name => $raw) {
            self::assertFalse(ImapMessageParser::mimeBounded($raw), $name);
            $parsed = $parser->parse($raw);
            self::assertFalse($parsed->bounded, $name);
            self::assertNull($parsed->text, $name);
            self::assertSame([], $parsed->attachments, $name);
        }
        self::assertTrue($parser->parse(ImapMessages::rich())->bounded);

        // A large crafted part (2 MB of short lines, no blank line) is refused by the line bound before the library.
        self::assertFalse(ImapMessageParser::mimeBounded($head . "--b\r\n" . str_repeat("a\r\n", 700_000)));
    }

    public function testNestedMultipartsHaveAByteBudget(): void
    {
        // Audit ZLD-v-H-1: eight full-size nested levels (each copied again by the library) trip the budget; the same
        // nesting around a small body does not (so it is the budget, not the depth cap).
        $nested = static function (int $padding): string {
            $raw = "Subject: nested\r\nContent-Type: multipart/mixed; boundary=\"b0\"\r\n\r\n";
            for ($level = 0; $level < 7; ++$level) {
                $raw .= "--b{$level}\r\nContent-Type: multipart/mixed; boundary=\"b" . ($level + 1) . "\"\r\n\r\n";
            }
            $raw .= "--b7\r\nContent-Type: text/plain\r\n\r\n" . str_repeat(str_repeat('a', 78) . "\r\n", $padding) . "\r\n";
            for ($level = 7; $level >= 0; --$level) {
                $raw .= "--b{$level}--\r\n";
            }

            return $raw;
        };
        self::assertTrue(ImapMessageParser::mimeBounded($nested(10)));
        self::assertFalse(ImapMessageParser::mimeBounded($nested(4000)), '8 levels x 320 KB > message + slack');
        self::assertFalse((new ImapMessageParser())->parse($nested(4000))->bounded);

        // One full-size wrapper around a small alternative passes (the usual related / alternative shape).
        $wrapped = "Subject: w\r\nContent-Type: multipart/mixed; boundary=\"m\"\r\n\r\n--m\r\nContent-Type: multipart/related; boundary=\"r\"\r\n\r\n"
            . "--r\r\nContent-Type: multipart/alternative; boundary=\"a\"\r\n\r\n--a\r\nContent-Type: text/plain\r\n\r\nhi\r\n--a--\r\n"
            . "--r\r\nContent-Type: image/png\r\n\r\n" . str_repeat(str_repeat('A', 76) . "\r\n", 20_000) . "--r--\r\n--m--\r\n";
        self::assertTrue(ImapMessageParser::mimeBounded($wrapped));
    }

    public function testLongHeaderFieldsAreNotParsed(): void
    {
        // Audit ZLD-v-L-2: an unfolded field over MAX_HEADER_FIELD_BYTES, at the top or in a part.
        $folded = 'To: ' . str_repeat("a@example.org,\r\n ", 1200) . "z@example.org\r\n";
        self::assertGreaterThan(ImapMessageParser::MAX_HEADER_FIELD_BYTES, strlen($folded));
        self::assertFalse(ImapMessageParser::mimeBounded("Subject: x\r\n" . $folded . "\r\nbody\r\n"));
        self::assertFalse(ImapMessageParser::mimeBounded("Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nX-Long: " . str_repeat('v', ImapMessageParser::MAX_HEADER_FIELD_BYTES) . "\r\n\r\nx\r\n--b--\r\n"));
        self::assertTrue(ImapMessageParser::mimeBounded("Subject: x\r\nTo: " . str_repeat("a@example.org,\r\n ", 500) . "z@example.org\r\n\r\nbody\r\n"));
    }

    public function testMessagesOverTheParseCapKeepTheirHeaders(): void
    {
        // Audit ZLD-v-H-1: imap.max_parse_bytes; checked before any closure or library.
        $parsed = (new ImapMessageParser(null, 100))->parse(ImapMessages::rich());
        self::assertFalse($parsed->bounded);
        self::assertNull($parsed->text);
        self::assertNotSame([], $parsed->headers);
        self::assertTrue((new ImapMessageParser())->parse(ImapMessages::rich())->bounded);
    }

    public function testPartCountsAddUpAcrossLevels(): void
    {
        // Each level alone stays under MAX_MIME_PARTS; nested and sibling parts together do not.
        $inner = '';
        for ($i = 0; $i < 490; ++$i) {
            $inner .= "--i\r\nContent-Type: text/plain\r\n\r\nx\r\n";
        }
        $siblings = str_repeat("--o\r\nContent-Type: text/plain\r\n\r\ny\r\n", 20);
        $raw      = "Content-Type: multipart/mixed; boundary=\"o\"\r\n\r\n--o\r\nContent-Type: multipart/mixed; boundary=\"i\"\r\n\r\n" . $inner . "--i--\r\n" . $siblings . "--o--\r\n";
        self::assertFalse(ImapMessageParser::mimeBounded($raw));

        // A part without an empty line but with few lines: its lines are all header (as the library reads it).
        self::assertTrue(ImapMessageParser::mimeBounded("Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n--b\r\nContent-Type: text/plain\r\nX-No-Blank: 1\r\n--b--\r\n"));
    }

    public function testAddressesAndPartHeadersHaveAMessageBudget(): void
    {
        // Audit ZLD-v2-H-1: the library decodes every address of every part; each field alone stays under 16 KB.
        $field = 'To: ' . implode(', ', array_fill(0, 600, 'a@example.org')) . "\r\n";
        self::assertLessThan(ImapMessageParser::MAX_HEADER_FIELD_BYTES, strlen($field));
        $part = "--b\r\nContent-Type: text/plain\r\n" . $field . "\r\nx\r\n";
        $raw  = "Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n" . str_repeat($part, 4) . "--b--\r\n";
        self::assertFalse(ImapMessageParser::mimeBounded($raw), '4 x 1201 address words > MAX_ADDRESS_WORDS');
        self::assertTrue(ImapMessageParser::mimeBounded("Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n" . str_repeat($part, 3) . "--b--\r\n"));
        // Folded continuation lines of an address field count; other fields do not.
        $list = implode(",\r\n ", array_fill(0, 700, 'a@b.c')) . "\r\n";
        self::assertFalse(ImapMessageParser::mimeBounded(str_repeat('Reply-To: ' . $list, 3) . "\r\nbody\r\n"));
        self::assertTrue(ImapMessageParser::mimeBounded(str_repeat('X-List: ' . $list, 3) . "\r\nbody\r\n"));

        // All part headers together: 60 parts x 5 KB of headers > MAX_PART_HEADERS_TOTAL_BYTES.
        $wide = "--b\r\nContent-Type: text/plain\r\nX-Pad: " . str_repeat('p', 5000) . "\r\n\r\nx\r\n";
        self::assertFalse(ImapMessageParser::mimeBounded("Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n" . str_repeat($wide, 60) . "--b--\r\n"));
        self::assertTrue(ImapMessageParser::mimeBounded("Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n" . str_repeat($wide, 40) . "--b--\r\n"));
    }

    public function testTheParseCapCountsTheCrlfConversionAndTheMemoryLimit(): void
    {
        // Audit ZLD-v2-L-1: 60 LF-only lines of 2 bytes are 120 bytes, 180 once converted.
        $lf = "Subject: s\n\n" . str_repeat("x\n", 60);
        self::assertTrue((new ImapMessageParser(null, 200, null, '-1'))->parse($lf)->bounded);
        self::assertFalse((new ImapMessageParser(null, 190, null, '-1'))->parse($lf)->bounded, '132 bytes, 194 once converted');
        self::assertTrue((new ImapMessageParser(null, 200, null, '-1'))->parse(str_replace("\n", "\r\n", $lf))->bounded, 'CRLF already');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(self::stringContains('memory_limit'), ['configured' => 10_485_760, 'effective' => 4_194_304]);
        self::assertSame(4_194_304, (new ImapMessageParser(null, 10_485_760, $logger, '64M'))->effectiveMaxParseBytes);
        self::assertSame(10_485_760, (new ImapMessageParser(null, 10_485_760, null, '1G'))->effectiveMaxParseBytes);
        self::assertSame(10_485_760, (new ImapMessageParser(null, 10_485_760, null, '-1'))->effectiveMaxParseBytes);
        self::assertGreaterThan(0, (new ImapMessageParser())->effectiveMaxParseBytes);
        self::assertSame(1024, ImapMessageParser::bytes('1k'));
        self::assertSame(3 * 1_073_741_824, ImapMessageParser::bytes(' 3G '));
        self::assertSame(512, ImapMessageParser::bytes('512'));
        self::assertSame(0, ImapMessageParser::bytes('-1'));
        self::assertSame(0, ImapMessageParser::bytes('lots'));
    }

    public function testTheRunnerIsBehindThePreScanAndItsAbortIsHeadersOnly(): void
    {
        // Audit ZLD-v2-I-1 / ZLD-v3-H-1, with a fake child runner: success, could not read, stopped (time, memory, crash).
        $runner = new class implements ImapMimeRunnerInterface {
            /** @var list<string> */
            public array $seen = [];

            public ?ImapMimeResult $answer = null;

            public ?RuntimeException $abort = null;

            public function run(string $raw): ?ImapMimeResult
            {
                $this->seen[] = $raw;
                if ($this->abort instanceof RuntimeException) {
                    throw $this->abort;
                }

                return $this->answer;
            }
        };
        $log    = new RecordingLogger();
        $parser = new ImapMessageParser($runner, logger: $log);
        self::assertFalse($parser->parse(ImapMessages::crafted())->bounded);
        self::assertSame([], $runner->seen, 'never given what the pre-scan refuses');

        $runner->answer = new ImapMimeResult('text', '<p>html</p>', [new ImapParsedAttachment('a.txt', 'text/plain', false, null, 'a')]);
        $parsed         = $parser->parse(ImapMessages::rich());
        self::assertSame(['text', '<p>html</p>', 'a.txt'], [$parsed->text, $parsed->html, $parsed->attachments[0]->filename]);
        self::assertTrue($parsed->bounded);

        $runner->answer = null;
        $unread         = $parser->parse(ImapMessages::rich());
        self::assertTrue($unread->bounded);
        self::assertNull($unread->text);

        $runner->abort = new ImapMimeAborted('The MIME parse exceeded its time.', ImapMimeAborted::TIME);
        $stopped       = $parser->parse(ImapMessages::rich());
        self::assertFalse($stopped->bounded, 'timeout / out of memory / crash: headers only, acknowledged');
        self::assertNull($stopped->text);
        self::assertNotSame([], $stopped->headers);
        self::assertCount(3, $runner->seen);
        // Audit ZLD-v5-M-1: every stop is logged with its reason, and so is a parse that could not run.
        $reasons = [];
        foreach ([ImapMimeAborted::MEMORY, ImapMimeAborted::CRASH] as $reason) {
            $runner->abort = new ImapMimeAborted('The MIME parse stopped.', $reason);
            self::assertFalse($parser->parse(ImapMessages::rich())->bounded);
        }
        $runner->abort = new ImapMimeUnavailable('The MIME parse could not start.');

        try {
            $parser->parse(ImapMessages::rich());
            self::fail('An unavailable parse is a transient failure.');
        } catch (ImapFailure $failure) {
            // Audit ZLD-v4-L-2: the machine failed, not the message: transient, never acknowledged.
            self::assertSame(ImapFailure::PARSE_UNAVAILABLE, $failure->kind);
        }
        foreach ($log->records as $record) {
            self::assertSame('warning', $record['level']);
            $reasons[] = $record['context']['reason'] ?? null;
        }
        self::assertSame([ImapMimeAborted::TIME, ImapMimeAborted::MEMORY, ImapMimeAborted::CRASH, ImapFailure::PARSE_UNAVAILABLE], $reasons);
        self::assertTrue($log->has('ran out of memory'));
    }

    public function testTheCountersFollowTheLibrarysFieldRules(): void
    {
        // Audit ZLD-v3-H-1: display-name words are charged; any whitespace continues a field; the colon may be far.
        $words = 'To: x' . str_repeat(' ', 5000) . "x <a@b.c>\r\n";
        self::assertFalse(ImapMessageParser::mimeBounded($words . "\r\nbody\r\n"), '5000 spaces in a display name');
        foreach (["\x0B", "\f", "\r"] as $space) {
            $folded = 'To: a@b.c' . str_repeat("\r\n" . $space . 'x y z w v u t s r q p o n m l k j i h g f e d c b a', 160) . "\r\n";
            self::assertFalse(ImapMessageParser::mimeBounded($folded . "\r\nbody\r\n"), 'continuation by ' . bin2hex($space));
        }
        $far = 'X-Padding-' . str_repeat('n', 100) . ': y' . "\r\n";
        self::assertTrue(ImapMessageParser::mimeBounded($far . "\r\nbody\r\n"));
        $farCc = 'Cc' . str_repeat(' ', 70) . ': ' . str_repeat('w ', 4100) . "\r\n";
        self::assertFalse(ImapMessageParser::mimeBounded("Subject: s\r\n" . $farCc . "\r\nbody\r\n"), 'a colon past 64 bytes');
    }
}
