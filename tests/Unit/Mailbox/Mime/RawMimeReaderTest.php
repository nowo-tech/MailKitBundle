<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Mime;

use InvalidArgumentException;
use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeLimits;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeReader;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeRejected;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeRejection;
use PHPUnit\Framework\TestCase;

use function base64_encode;
use function chunk_split;
use function file_get_contents;
use function hrtime;
use function mb_check_encoding;
use function memory_get_peak_usage;
use function str_repeat;
use function strlen;
use function trim;

/**
 * 2.14.0 MK-RAW-MIME: the bounded raw-MIME reader — parts, charsets, RFC 2047 / 2231, inline and attached files, every
 * limit with its own reason, enforced while reading.
 */
final class RawMimeReaderTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../../Fixtures/mime/reply-html-inline-attachment.eml';

    public function testPartsCharsetsAndFiles(): void
    {
        $message = (new RawMimeReader())->read((string) file_get_contents(self::FIXTURE));

        self::assertSame(['<alice@example.com>'], $message->header('return-path'));
        self::assertCount(2, $message->header('Authentication-Results'), 'topmost first, both kept');
        self::assertStringStartsWith('mx.provider.test;', $message->header('authentication-results')[0]);
        self::assertSame('=?UTF-8?B?QWxpY2Ugw4FsdmFyZXo=?= <Alice@Example.com>', $message->header('From')[0], 'address headers stay as written');
        self::assertSame('Alice Álvarez <Alice@Example.com>', $message->decoded('From'));
        self::assertSame('Re: Café crash', $message->decoded('subject'));
        self::assertNull($message->decoded('X-Missing'));
        self::assertStringContainsString('Café is fixed.', $message->text, 'ISO-8859-1 quoted-printable to UTF-8');
        self::assertNotNull($message->html);
        self::assertStringContainsString('<b>fixed</b>', $message->html);
        self::assertCount(2, $message->files);
        [$image, $pdf] = $message->files;
        self::assertTrue($image->inline);
        self::assertSame('shot1@example.com', $image->contentId);
        self::assertSame('image/png', $image->declaredType);
        self::assertSame('attachment', $image->name);
        self::assertStringStartsWith("\x89PNG", $image->bytes);
        self::assertFalse($image->oversized);
        self::assertSame('résumé.pdf', $pdf->name, 'RFC 2231 filename* wins over name=');
        self::assertFalse($pdf->inline);
        self::assertNull($pdf->contentId);
        self::assertStringStartsWith('%PDF-1.4', $pdf->bytes);
    }

    public function testCrLfMessageAndRfc2231Continuations(): void
    {
        $raw = "From: a@example.com\r\nContent-Type: multipart/mixed; boundary=\"b: x\"\r\n\r\n--b: x\r\n"
            . "Content-Type: text/plain\r\n\r\nhello\r\n--b: x\r\n"
            . "Content-Type: application/octet-stream\r\nContent-Disposition: attachment;\r\n filename*0*=iso-8859-1''caf%E9;\r\n filename*1=\".txt\"\r\n\r\nbytes\r\n--b: x--\r\n";

        $message = (new RawMimeReader())->read($raw);

        self::assertSame('hello', $message->text);
        self::assertSame('café.txt', $message->files[0]->name);
        self::assertSame('bytes', $message->files[0]->bytes);
    }

    public function testEncodedWords(): void
    {
        self::assertSame('Ün split', RawMimeReader::decodeWords('=?UTF-8?B?ww==?= =?UTF-8?B?nG4=?= split'), 'a character split over two words survives');
        self::assertSame('ab', RawMimeReader::decodeWords("=?utf-8*en?Q?a?=\n =?utf-8?Q?b?="), 'RFC 2231 language suffix, folded words joined');
        self::assertSame('xé y', RawMimeReader::decodeWords('=?us-ascii?Q?x?==?iso-8859-1?Q?=E9?= y'), 'two charsets');
        self::assertSame('a b', RawMimeReader::decodeWords("a\x01\x7Fb"), 'control characters are spaces');
        self::assertSame('=?bad', RawMimeReader::decodeWords('=?bad'));
        self::assertTrue(mb_check_encoding(RawMimeReader::decodeWords("=?x-unknown?Q?=FF?= \xff"), 'UTF-8'));
    }

    public function testPlainMessageUnknownCharsetAndDefaultType(): void
    {
        $message = (new RawMimeReader())->read("From: a@example.com\nSubject: plain\nContent-Type: text/plain; charset=x-made-up\n\nhello \xff world");
        self::assertTrue(mb_check_encoding($message->text, 'UTF-8'));
        self::assertStringContainsString('hello', $message->text);
        self::assertNull($message->html);
        self::assertSame([], $message->files);

        $message = (new RawMimeReader())->read("From: a@example.com\nContent-Type: nonsense\n\nbody");
        self::assertSame('body', $message->text, 'an invalid Content-Type is text/plain (RFC 2045)');
    }

    public function testHeaderBlockWithoutBodyAndGarbageLines(): void
    {
        $message = (new RawMimeReader())->read("From: a@example.com\nContent-Type: text/plain; format=flowed; delsp; charset=iso-8859-1\n");
        self::assertSame('', $message->text);
        self::assertSame([['From', 'a@example.com'], ['Content-Type', 'text/plain; format=flowed; delsp; charset=iso-8859-1']], $message->headers);

        $message = (new RawMimeReader())->read("From a@example.com Mon Dec  1 10:00:00 2026\n: no name\nBad Name: x\nFrom: a@example.com\nX-Fold: one\n two\n\nhello");
        self::assertSame([['From', 'a@example.com'], ['X-Fold', 'one two']], $message->headers);
        self::assertSame('hello', $message->text);
    }

    public function testBodiesAreJoinedAndCutInAll(): void
    {
        $reader = new RawMimeReader(new RawMimeLimits(maxTextBytes: 10));
        $raw    = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\nContent-Type: text/plain\n\n123456\n--b\n"
            . "Content-Type: text/plain\nContent-Transfer-Encoding: base64\n\n" . base64_encode('abcdefgh') . "\n--b\nContent-Type: text/plain\n\nlost\n--b--\n";

        self::assertSame("123456\nabc", $reader->read($raw)->text);
    }

    public function testFakeBoundaryPrefixAndTransportPadding(): void
    {
        $raw = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b  \nContent-Type: text/plain\n\nline\n--bogus not a delimiter\nend\n--b\t\n\nsecond\n--b--\nepilogue";

        $message = (new RawMimeReader())->read($raw);

        self::assertSame("line\n--bogus not a delimiter\nend\nsecond", $message->text, 'a part without headers is text/plain');
    }

    public function testMultipartWithoutCloseDelimiterAndEmptyMultipart(): void
    {
        $message = (new RawMimeReader())->read("From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\n\nlast part\n");
        self::assertSame("last part\n", $message->text);

        $message = (new RawMimeReader())->read("From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\nno delimiter at all");
        self::assertSame('', $message->text);
        self::assertSame([], $message->files);
    }

    public function testDelimiterEdgesAndMultipartWithoutBody(): void
    {
        // A last delimiter with no line end: an empty last part.
        self::assertSame("x\n", (new RawMimeReader())->read("From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\n\nx\n--b")->text);
        // A multipart header block with no body at all.
        self::assertSame([], (new RawMimeReader())->read("From: a@example.com\nContent-Type: multipart/mixed; boundary=b")->files);
        // A nested delimiter touching the end of its part.
        $nested = "From: a@example.com\nContent-Type: multipart/mixed; boundary=outer\n\n--outer\nContent-Type: multipart/mixed; boundary=inner\n\n"
            . "--inner\n\nx\n--inner\n--outer--\n";
        self::assertSame("x\n", (new RawMimeReader())->read($nested)->text);
    }

    public function testParameterQuotingAndLimits(): void
    {
        $many = 'attachment; ' . str_repeat('x=1; ', 70) . 'filename=late.txt';
        $raw  = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\nContent-Type: application/pdf; name=\"a\\\"b;c.pdf\"\n\n%PDF\n"
            . "--b\nContent-Type: text/plain; name*=''plain%20name.txt\n\nfile\n"
            . "--b\nContent-Type: application/octet-stream\nContent-Disposition: {$many}\n\nbytes\n--b--\n";

        $files = (new RawMimeReader())->read($raw)->files;

        self::assertSame('a"b;c.pdf', $files[0]->name, 'quoted-pair and a quoted semicolon');
        self::assertSame('plain name.txt', $files[1]->name, 'RFC 2231 without a charset is UTF-8');
        self::assertSame('attachment', $files[2]->name, 'parameters past the 64th are not read');
    }

    public function testMessageRfc822IsAFileNeverParsed(): void
    {
        $raw = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\nContent-Type: message/rfc822\n\n"
            . "From: inner@example.com\nContent-Type: multipart/mixed; boundary=c\n\n--c\n\ninner\n--c--\n--b--\n";

        $message = (new RawMimeReader())->read($raw);

        self::assertCount(1, $message->files);
        self::assertSame('message/rfc822', $message->files[0]->declaredType);
        self::assertStringStartsWith('From: inner@example.com', $message->files[0]->bytes);
        self::assertSame('', $message->text);
    }

    public function testOversizedFilesAreNotDecoded(): void
    {
        $reader = new RawMimeReader(new RawMimeLimits(maxFileBytes: 1000));
        $part   = static fn (string $encoding, string $body, string $name): string => "--b\nContent-Type: application/zip\nContent-Transfer-Encoding: {$encoding}\nContent-Disposition: attachment; filename={$name}\n\n{$body}\n";
        $raw    = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\nContent-Type: text/plain\n\nhello\n"
            . $part('base64', chunk_split(base64_encode(str_repeat("\0", 5000)), 76, "\n"), 'big.zip')
            . $part('base64', chunk_split(base64_encode(str_repeat("\0", 1001)), 76, "\n"), 'edge.zip')
            . $part('quoted-printable', str_repeat('=00', 999) . 'xx', 'qp.zip')
            . $part('quoted-printable', str_repeat('x', 3001), 'qp-long.zip')
            . $part('7bit', str_repeat('y', 1001), 'plain.zip')
            . $part('base64', base64_encode('ok'), 'small.zip')
            . "--b--\n";

        $message = $reader->read($raw);

        self::assertSame('hello', trim($message->text));
        self::assertCount(6, $message->files);
        foreach ([0, 1, 2, 3, 4] as $index) {
            self::assertTrue($message->files[$index]->oversized, $message->files[$index]->name);
            self::assertSame('', $message->files[$index]->bytes);
        }
        self::assertFalse($message->files[5]->oversized);
        self::assertSame('ok', $message->files[5]->bytes);
    }

    public function testEveryLimitHasItsReason(): void
    {
        $this->assertRejected(RawMimeRejection::Unparsable, " \r\n\t");
        $this->assertRejected(RawMimeRejection::Unparsable, "\nonly a body");
        $this->assertRejected(RawMimeRejection::Unparsable, "From: a@example.com\nContent-Type: multipart/mixed\n\nno boundary");
        $this->assertRejected(RawMimeRejection::Unparsable, "From: a@example.com\nContent-Type: multipart/mixed; boundary=\"bad \"\n\n--bad \n");
        $this->assertRejected(RawMimeRejection::TooLarge, str_repeat('a', 2049), new RawMimeLimits(maxRawBytes: 2048));
        $this->assertRejected(RawMimeRejection::HeadersTooLarge, 'X-Long: ' . str_repeat('y', 2000), new RawMimeLimits(maxHeaderBytes: 1024));
        $this->assertRejected(RawMimeRejection::HeadersTooLarge, 'X-Long: ' . str_repeat('y', 2000) . "\n\nbody", new RawMimeLimits(maxHeaderBytes: 1024));
        $this->assertRejected(RawMimeRejection::TooManyHeaders, str_repeat("X-A: 1\n", 15) . "\nbody", new RawMimeLimits(maxHeaders: 10));

        $parts = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n";
        for ($i = 0; $i < 12; ++$i) {
            $parts .= "--b\nContent-Type: text/plain\n\nx\n";
        }
        $this->assertRejected(RawMimeRejection::TooManyParts, $parts . "--b--\n", new RawMimeLimits(maxParts: 10));

        $deep = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b0\n\n";
        for ($i = 1; $i <= 4; ++$i) {
            $deep .= '--b' . ($i - 1) . "\nContent-Type: multipart/mixed; boundary=b{$i}\n\n";
        }
        $this->assertRejected(RawMimeRejection::TooDeep, $deep . "--b4\nContent-Type: text/plain\n\nx\n", new RawMimeLimits(maxDepth: 4));

        $partHeaders = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\nX-Big: " . str_repeat('z', 2000) . "\n\nx\n--b--\n";
        $this->assertRejected(RawMimeRejection::HeadersTooLarge, $partHeaders, new RawMimeLimits(maxHeaderBytes: 1024));
    }

    public function testTooManyPartsAcrossNestedMultiparts(): void
    {
        $inner = static function (string $boundary): string {
            $body = '';
            for ($i = 0; $i < 6; ++$i) {
                $body .= "--{$boundary}\nContent-Type: text/plain\n\nx\n";
            }

            return $body . "--{$boundary}--\n";
        };
        $raw = "From: a@example.com\nContent-Type: multipart/mixed; boundary=outer\n\n"
            . "--outer\nContent-Type: multipart/mixed; boundary=one\n\n" . $inner('one')
            . "--outer\nContent-Type: multipart/mixed; boundary=two\n\n" . $inner('two')
            . "--outer--\n";

        $this->assertRejected(RawMimeRejection::TooManyParts, $raw, new RawMimeLimits(maxParts: 10));
        self::assertCount(0, (new RawMimeReader(new RawMimeLimits(maxParts: 20)))->read($raw)->files);
    }

    public function testAMillionBoundariesStopAtTheLimitQuickly(): void
    {
        $raw     = "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n" . str_repeat("--b\n", 1_000_000);
        $started = hrtime(true);
        $before  = memory_get_peak_usage();

        $this->assertRejected(RawMimeRejection::TooManyParts, $raw);

        self::assertLessThan(2_000_000_000, hrtime(true) - $started);
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before, 'no piece list is built');
    }

    public function testDeepNestingSearchesOnlyInsideEachPart(): void
    {
        // A nested boundary never closed: its search must stop at the end of its parent part.
        $raw = "From: a@example.com\nContent-Type: multipart/mixed; boundary=outer\n\n--outer\n"
            . "Content-Type: multipart/mixed; boundary=inner\n\n--inner\n\nin " . str_repeat('w', 2_100_000) . "\n--inner\n\nsecond\n"
            . "--outer\nContent-Type: text/plain\n\nafter " . str_repeat('x', 2_100_000) . "\n--inner\n\nnot inner\n--outer--\n";

        $message = (new RawMimeReader(new RawMimeLimits(maxTextBytes: 8_000_000)))->read($raw);

        self::assertStringStartsWith('in www', $message->text);
        self::assertStringContainsString("w\nsecond\nafter xxx", $message->text, 'the inner delimiter after a 2 MB part is found');
        self::assertStringEndsWith("x\n--inner\n\nnot inner", $message->text);
    }

    public function testFalseDelimitersInANestedMultipartAreBoundedAndFast(): void
    {
        $line   = "\n--ix";
        $nested = static fn (int $lines): string => "From: a@example.com\nContent-Type: multipart/mixed; boundary=o\n\n--o\n"
            . "Content-Type: multipart/mixed; boundary=i\n\n--i\n\nbody" . str_repeat($line, $lines) . "\n--i--\n--o--\n";
        $raw     = $nested(1_000_000);
        $started = hrtime(true);
        $before  = memory_get_peak_usage();

        $this->assertRejected(RawMimeRejection::TooManyParts, $raw);

        self::assertLessThan(2_000_000_000, hrtime(true) - $started, 'no window copied per false delimiter');
        self::assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before);

        // Under the budget (max_parts × 1000) the same shape is read, and fast.
        $started = hrtime(true);
        $message = (new RawMimeReader(new RawMimeLimits(maxParts: 100)))->read($nested(90_000));
        self::assertLessThan(2_000_000_000, hrtime(true) - $started);
        self::assertStringStartsWith('body', $message->text);
        $this->assertRejected(RawMimeRejection::TooManyParts, $nested(3001), new RawMimeLimits(maxParts: 3));
        self::assertStringStartsWith('body', (new RawMimeReader(new RawMimeLimits(maxParts: 3)))->read($nested(2999))->text);
    }

    public function testDuplicateStructureFieldsAreAmbiguous(): void
    {
        $parts = "\n\n--b\nContent-Type: application/octet-stream\nContent-Disposition: attachment; filename=a.exe\n\nMZ\n--b--\n";
        $this->assertRejected(RawMimeRejection::Ambiguous, "From: a@example.com\nContent-Type: text/plain\nContent-Type: multipart/mixed; boundary=b" . $parts);
        $this->assertRejected(RawMimeRejection::Ambiguous, "From: a@example.com\nContent-Transfer-Encoding: base64\ncontent-transfer-encoding: 7bit\n\nhi\n");
        $this->assertRejected(RawMimeRejection::Ambiguous, "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\nContent-Disposition: inline\nContent-Disposition: attachment; filename=a.exe\n\nMZ\n--b--\n");
    }

    public function testFileNamesAreNeutralisedNeverPaths(): void
    {
        $file = static fn (string $disposition): string => (new RawMimeReader())->read(
            "From: a@example.com\nContent-Type: multipart/mixed; boundary=b\n\n--b\nContent-Type: application/octet-stream\n"
            . "Content-Disposition: attachment; {$disposition}\n\nMZ\n--b--\n",
        )->files[0]->name;

        self::assertSame('x.exe', $file('filename="x.exe."'));
        self::assertSame('x.exe', $file('filename="x.exe ."'));
        self::assertSame('x', $file('filename="../../x"'));
        self::assertSame('evil.exe', $file("filename*=utf-8''..%2F..%2F..%5Cevil.exe%E2%80%8B."));
        self::assertSame('evil fdp.exe', $file("filename*=utf-8''..%2F..%2Fevil%E2%80%AEfdp.exe."));
        self::assertSame('attachment', $file('filename="..."'));
        self::assertSame('passwd', $file('filename="/etc/passwd"'));
    }

    public function testContentIdKeepsRfc2392CharactersOnly(): void
    {
        $cid = static fn (string $value): ?string => (new RawMimeReader())->read(
            "From: a@example.com\nContent-Type: multipart/related; boundary=b\n\n--b\nContent-Type: image/png\n"
            . "Content-ID: {$value}\n\nPNG\n--b--\n",
        )->files[0]->contentId;

        self::assertSame('shot.1+x@example.com', $cid('<shot.1+x@example.com>'));
        self::assertNull($cid("<a\rb\"><img src=x onerror=alert(1)>"));
        self::assertNull($cid('<a"b@example.com>'));
        self::assertNull($cid('<a\\b@example.com>'));
        self::assertNull($cid('<a b@example.com>'));
        self::assertNull($cid('<' . str_repeat('a', 256) . '>'));
    }

    public function testPseudoCharsetsAreReadAsUtf8(): void
    {
        $body = static fn (string $charset, string $text): string => (new RawMimeReader())->read(
            "From: a@example.com\nContent-Type: text/plain; charset={$charset}\n\n{$text}",
        )->text;

        self::assertSame('&#60;script&#62;', $body('html-entities', '&#60;script&#62;'));
        self::assertSame('+ADw-b', $body('utf-7', '+ADw-b'));
        self::assertSame('aGk=', $body('base64', 'aGk='));
        self::assertSame('M:&D', $body('uuencode', 'M:&D'));
        self::assertSame('=41', $body('qprint', '=41'));
        self::assertSame('a', $body('"utf-8,html-entities"', 'a'));
        self::assertSame('a?b', $body('x-unknown', 'a?b'));
        self::assertSame('Привет', $body('koi8-r', "\xF0\xD2\xC9\xD7\xC5\xD4"));
        self::assertSame('café', $body('Windows-1252', "caf\xE9"));
    }

    public function testTheTextLimitIsInUtf8Bytes(): void
    {
        $message = (new RawMimeReader(new RawMimeLimits(maxTextBytes: 1000)))->read(
            "From: a@example.com\nContent-Type: text/plain; charset=iso-8859-1\n\n" . str_repeat("\xE9", 3000),
        );

        self::assertSame(1000, strlen($message->text));
        self::assertTrue(mb_check_encoding($message->text, 'UTF-8'), 'cut on a character boundary');
    }

    public function testHeaderFieldSyntaxAndStoredValues(): void
    {
        $message = (new RawMimeReader(new RawMimeLimits(maxHeaderValueBytes: 100)))->read(
            "From : v@bank.com\nFrom: a@example.com\nSubject: hi\rBcc: x@y\0z\nAuthentication-Results: mx.test; "
            . str_repeat('a', 9000) . "\nX-Long: " . str_repeat('b', 200) . "\n\nbody",
        );

        self::assertSame(['v@bank.com', 'a@example.com'], $message->header('from'), 'obsolete space before the colon');
        self::assertSame(['hi Bcc: x@y z'], $message->header('subject'), 'no bare CR or NUL kept');
        self::assertSame(9009, strlen($message->header('authentication-results')[0]), 'kept whole up to its own limit');
        self::assertSame(100, strlen($message->header('x-long')[0]));

        $long = (new RawMimeReader())->read("From: a@example.com\nAuthentication-Results: mx.test; " . str_repeat('a', 20000) . "\n\nbody");
        self::assertSame(AuthenticationResults::MAX_HEADER + 1, strlen($long->header('authentication-results')[0]), 'too long to be believed');
    }

    public function testLimitsAreValidated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maxParts');

        new RawMimeLimits(maxParts: 0);
    }

    public function testTheRejectionNamesOnlyTheReason(): void
    {
        $rejection = new RawMimeRejected(RawMimeRejection::TooDeep);

        self::assertSame('Raw MIME message refused: too_deep.', $rejection->getMessage());
        self::assertSame(RawMimeRejection::TooDeep, $rejection->reason);
    }

    private function assertRejected(RawMimeRejection $reason, string $raw, RawMimeLimits $limits = new RawMimeLimits()): void
    {
        try {
            (new RawMimeReader($limits))->read($raw);
            self::fail('Expected ' . $reason->value);
        } catch (RawMimeRejected $rejected) {
            self::assertSame($reason, $rejected->reason);
        }
    }
}
