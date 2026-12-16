<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Imap\ImapParsedMessage;
use Nowo\MailKitBundle\Mailbox\Imap\ImapParsedMessageMemo;
use PHPUnit\Framework\TestCase;

/**
 * 2.12.0 audit ZLD-v2-H-1: one entry, per key, expiring by itself (worker mode without reset).
 */
final class ImapParsedMessageMemoTest extends TestCase
{
    public function testOneEntryThatExpires(): void
    {
        $now  = 0;
        $memo = new ImapParsedMessageMemo(static function () use (&$now): int {
            return $now;
        });
        $message = new ImapParsedMessage([], null, null, []);
        self::assertNull($memo->get('a'));
        $memo->put('a', $message);
        self::assertSame($message, $memo->get('a'));
        self::assertNull($memo->get('b'));
        $now = ImapParsedMessageMemo::TTL_SECONDS * 1_000_000_000;
        self::assertNull($memo->get('a'), 'expired');
        $now = 0;
        self::assertNull($memo->get('a'), 'released at expiry, not only hidden');
        $memo->put('b', $message);
        self::assertNull($memo->get('a'), 'replaced');
        $clock = new ImapParsedMessageMemo();
        $clock->put('x', $message);
        self::assertSame($message, $clock->get('x'), 'the default clock');
    }
}
