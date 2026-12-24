<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Address;

use Nowo\MailKitBundle\Mailbox\Address\MailboxParser;
use PHPUnit\Framework\TestCase;

use function str_repeat;

/**
 * 2.14.0 MK-RAW-MIME: From is the real mailbox, never a display name; several mailboxes or From fields are none.
 */
final class MailboxParserTest extends TestCase
{
    public function testDisplayNamesAndCommentsAreIgnored(): void
    {
        self::assertSame('a@example.com', MailboxParser::single('Alice <A@Example.com>'));
        self::assertSame('a@example.com', MailboxParser::single('a@example.com (Alice)'));
        self::assertSame('a@example.com', MailboxParser::single('"Alice \"the\" <b@evil.test>" <a@example.com>'));
        self::assertSame('attacker@evil.test', MailboxParser::single('"victim@example.com <victim@example.com>" <attacker@evil.test>'));
        self::assertSame('attacker@evil.test', MailboxParser::single('(victim@example.com) attacker@evil.test'));
        self::assertSame('a@example.com', MailboxParser::single('(nested (comment) <b@evil.test>) a@example.com'));
    }

    public function testNoneWhenSeveralOrMalformed(): void
    {
        self::assertSame('', MailboxParser::single('a@example.com, b@example.com'));
        self::assertSame('', MailboxParser::single('<a@example.com> <b@example.com>'));
        self::assertSame('', MailboxParser::single('<a@example.com'));
        self::assertSame('', MailboxParser::single('"unbalanced <a@example.com>'));
        self::assertSame('', MailboxParser::single('(unbalanced a@example.com'));
        self::assertSame('', MailboxParser::single('closing) a@example.com'));
        self::assertSame('', MailboxParser::single('not an address'));
        self::assertSame('', MailboxParser::single("a\0b@evil.test"), 'control bytes in the local part');
        self::assertSame('', MailboxParser::single("<a\x01@bank.com>"));
        self::assertSame('', MailboxParser::single("a\x7F@bank.com"));
        self::assertSame('', MailboxParser::single('a@bank..com'), 'an empty label');
        self::assertSame('', MailboxParser::single('a@.bank.com'));
        self::assertSame('', MailboxParser::single('<a@bank.com.>'));
        self::assertSame('', MailboxParser::single('a@-bank.com'));
        self::assertSame('', MailboxParser::single('a@' . str_repeat('a', 64) . '.com'), 'a label over 63 characters');
        self::assertSame('a.b@mail-1.example.com', MailboxParser::single('a.b@Mail-1.Example.com'));
        self::assertSame('', MailboxParser::single('  '));
        self::assertSame('', MailboxParser::single(str_repeat('a', MailboxParser::MAX_VALUE + 1)));
    }

    public function testFromHeaders(): void
    {
        self::assertSame('a@example.com', MailboxParser::fromHeaders(['Alice <a@example.com>']));
        self::assertSame('', MailboxParser::fromHeaders(['a@example.com', 'b@evil.test']), 'two From fields match no account');
        self::assertSame('', MailboxParser::fromHeaders([]));
    }

    public function testListsGroupsAndRecipients(): void
    {
        self::assertSame(['a@x.test', 'b@x.test', 'c@x.test'], MailboxParser::all('team: a@x.test, "B" <b@x.test>; c@x.test'));
        self::assertSame(['reply+eyJpIjoiQ.Ab9@inbound.test', 'B@x.test'], MailboxParser::recipients('Beacon <reply+eyJpIjoiQ.Ab9@Inbound.TEST>, B@X.test'));
        self::assertSame('reply+AbC@x.test', MailboxParser::recipient('<reply+AbC@X.Test>'));
        self::assertSame('', MailboxParser::recipient('a@x.test, b@x.test'));
        self::assertSame([], MailboxParser::recipients('not an address'));
        self::assertSame('reply+abc@x.test', MailboxParser::single('reply+AbC@X.Test'), 'From is lower case (account lookup)');
    }

    public function testDomainOf(): void
    {
        self::assertSame('example.com', MailboxParser::domainOf('Alice <alice@Example.com>'));
        self::assertSame('example.com', MailboxParser::domainOf('alice@Example.COM.'));
        self::assertSame('example.com', MailboxParser::domainOf('"x@evil.test" <alice@example.com>'));
        self::assertSame('', MailboxParser::domainOf('no-at-sign'));
    }
}
