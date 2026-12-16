<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use function base64_encode;
use function chunk_split;
use function implode;
use function str_repeat;

/**
 * Raw RFC 5322 messages for the IMAP tests (fake addresses only).
 */
final class ImapMessages
{
    /**
     * A plain-text message.
     *
     * @param array<string, string> $headers extra headers
     */
    public static function text(string $subject = 'Hello', string $body = 'Hi there', string $from = 'Pedro <pedro@example.org>', string $id = 'm1@example.org', array $headers = []): string
    {
        $lines = [
            'From: ' . $from,
            'To: inbox@example.com',
            'Subject: ' . $subject,
            'Message-ID: <' . $id . '>',
            'Date: Tue, 15 Dec 2026 10:00:00 +0000',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=utf-8',
        ];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        return implode("\r\n", $lines) . "\r\n\r\n" . $body . "\r\n";
    }

    /**
     * A multipart message whose part has no blank line and many header lines (over the MIME parser's bounds).
     */
    public static function crafted(): string
    {
        return "Subject: crafted\r\nMessage-ID: <crafted@example.org>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b\"\r\n\r\n--b\r\nContent-Type: text/plain\r\n" . str_repeat("a\r\n", 5000) . "--b--\r\n";
    }

    /**
     * A multipart message with text, HTML, an inline image and a PDF attachment.
     */
    public static function rich(string $id = 'rich@example.org'): string
    {
        $png = base64_encode("\x89PNG\r\n\x1a\n" . 'fake-image');
        $pdf = base64_encode("%PDF-1.4\n% fake\n");

        return implode("\r\n", [
            'From: =?UTF-8?Q?J=C3=B6rg_D=C3=ADaz?= <Jorg@Example.org>',
            'Sender: "Robot, The" <robot@example.org>',
            'Reply-To: Team: alpha@example.org, "Beta (B)" <beta@example.org>;',
            'To: "Inbox" <inbox@example.com>, other@example.net (comment)',
            'Cc: carol@example.org',
            'Subject: =?UTF-8?B?UmU6IMOxYW5kw7o=?=',
            'Message-ID: <' . $id . '>',
            'In-Reply-To: <parent@example.org>',
            'References: <root@example.org>',
            '  <parent@example.org>',
            'List-Id: Updates <updates.example.org>',
            'Authentication-Results: mx.example.com; spf=pass; dkim=pass; dmarc=pass',
            // A sender can write both: an IMAP server keeps them (audit ZLD-M-1).
            'X-MS-Exchange-Organization-AuthAs: Anonymous',
            'Date: Tue, 15 Dec 2026 10:00:00 +0000 (UTC)',
            'MIME-Version: 1.0',
            'Content-Type: multipart/mixed; boundary="outer"',
            '',
            '--outer',
            'Content-Type: multipart/related; boundary="rel"',
            '',
            '--rel',
            'Content-Type: multipart/alternative; boundary="alt"',
            '',
            '--alt',
            'Content-Type: text/plain; charset=utf-8',
            '',
            'Plain body',
            '--alt',
            'Content-Type: text/html; charset=utf-8',
            '',
            '<p onclick="x()">Hello <b>rich</b> <img src="cid:logo@example.org"><script>bad()</script></p>',
            '--alt--',
            '--rel',
            'Content-Type: image/png; name="logo.png"',
            'Content-Disposition: inline; filename="logo.png"',
            'Content-ID: <logo@example.org>',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split($png, 76, "\r\n"),
            '--rel--',
            '--outer',
            'Content-Type: application/pdf; name="../report.pdf"',
            'Content-Disposition: attachment; filename="../report.pdf"',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split($pdf, 76, "\r\n"),
            '--outer--',
            '',
        ]);
    }
}
