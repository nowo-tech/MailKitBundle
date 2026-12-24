<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Graph\Inbound\InternalSender;

use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Imap\ImapMessageParser;
use Nowo\MailKitBundle\Mailbox\Mime\RawMimeReader;
use Nowo\MailKitBundle\Tests\Support\GraphInboundFixtures;
use PHPUnit\Framework\TestCase;

/**
 * 2.15.0 (probe P-4): `Authentication-Results-Original` — the sender tenant's own results, `dmarc=none` like an
 * internal message — is never read as `Authentication-Results`: header names are matched exactly (case-insensitive),
 * never by prefix, by the Graph normaliser, the IMAP parser and the raw-MIME reader whose values hosts give to
 * {@see AuthenticationResults::fromTrusted()}.
 */
final class AuthenticationResultsOriginalTest extends TestCase
{
    public function testTheOriginalHeaderIsNeverTakenForTheResults(): void
    {
        // Graph: the -Original value comes first, the real (topmost) one after it; Anonymous.
        $message = (new GraphMessageNormalizer(new InboundHtmlSanitizer()))->normalize('acme', 'projects@example.com', GraphInboundFixtures::message('m1', ['internetMessageHeaders' => [
            ['name' => 'Authentication-Results-Original', 'value' => 'dkim=none header.d=none; dmarc=none header.from=example.net'],
            ['name' => 'X-MS-Exchange-Organization-AuthAs', 'value' => 'Anonymous'],
            ['name' => 'Authentication-Results', 'value' => 'spf=pass smtp.mailfrom=example.net; dkim=pass header.d=example.net;dmarc=pass action=none header.from=example.net'],
        ]]), [], false);
        self::assertSame(['pass', 'pass', 'pass'], [$message->authentication->spf, $message->authentication->dkim, $message->authentication->dmarc]);

        // Without a real Authentication-Results, -Original yields nothing.
        $only = (new GraphMessageNormalizer(new InboundHtmlSanitizer()))->normalize('acme', 'projects@example.com', GraphInboundFixtures::message('m1', ['internetMessageHeaders' => [
            ['name' => 'X-MS-Exchange-Organization-AuthAs', 'value' => 'Anonymous'],
            ['name' => 'Authentication-Results-Original', 'value' => 'dkim=none; dmarc=none header.from=example.net'],
        ]]), [], false);
        self::assertNull($only->authentication->dmarc);

        $raw = "Authentication-Results-Original: dkim=none; dmarc=none header.from=example.net\r\nAuthentication-Results: mx.example.com; dmarc=pass header.from=example.net\r\nFrom: a@example.net\r\nSubject: s\r\n\r\nbody\r\n";
        self::assertSame(['mx.example.com; dmarc=pass header.from=example.net'], (new RawMimeReader())->read($raw)->header('authentication-results'));
        self::assertSame(['mx.example.com; dmarc=pass header.from=example.net'], ImapMessageParser::headers($raw)['authentication-results']);
    }
}
