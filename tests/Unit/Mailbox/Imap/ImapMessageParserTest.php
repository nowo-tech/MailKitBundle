<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Tests\Support\ImapMessages;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function mb_check_encoding;
use function str_repeat;
use function str_replace;
use function trim;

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

        $broken = (new ImapMessageParser(static fn (string $raw): never => throw new RuntimeException('unparsable')))->parse("Subject: kept\r\n\r\nbody");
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
}
