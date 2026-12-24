<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox\Mime;

use Nowo\MailKitBundle\Mailbox\Mime\LoopDetector;
use Nowo\MailKitBundle\Mailbox\Mime\LoopMarker;
use Nowo\MailKitBundle\Mailbox\Mime\LoopReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 2.14.0 MK-RAW-MIME: mail no person wrote (RFC 3834, bulk, lists, bounces, the host's own mail) is recognised; a
 * person's reply is not.
 */
final class LoopDetectorTest extends TestCase
{
    /**
     * @return iterable<string, array{0: list<array{0: string, 1: string}>, 1: string|null, 2: string, 3: LoopReason}>
     */
    public static function automated(): iterable
    {
        yield 'auto-replied' => [[['Auto-Submitted', 'auto-replied']], null, '', LoopReason::AutoSubmitted];
        yield 'auto-generated with params' => [[['auto-submitted', 'Auto-Generated; owner-email=x@y']], null, '', LoopReason::AutoSubmitted];
        yield 'x-autoreply' => [[['X-Autoreply', 'yes']], null, '', LoopReason::AutoReplyHeader];
        yield 'x-autorespond' => [[['X-Autorespond', '1']], null, '', LoopReason::AutoReplyHeader];
        yield 'x-autoresponder' => [[['X-AutoResponder', '1']], null, '', LoopReason::AutoReplyHeader];
        yield 'precedence bulk' => [[['Precedence', 'bulk']], null, '', LoopReason::BulkPrecedence];
        yield 'precedence list' => [[['Precedence', 'LIST']], null, '', LoopReason::BulkPrecedence];
        yield 'precedence junk' => [[['Precedence', 'junk']], null, '', LoopReason::BulkPrecedence];
        yield 'precedence with a comment' => [[['Precedence', 'bulk (x)']], null, '', LoopReason::BulkPrecedence];
        yield 'precedence with a parameter' => [[['Precedence', 'bulk; x']], null, '', LoopReason::BulkPrecedence];
        yield 'auto-submitted after a comment' => [[['Auto-Submitted', '(robot) auto-generated']], null, '', LoopReason::AutoSubmitted];
        yield 'list-id' => [[['List-Id', '<dev.lists.test>']], null, '', LoopReason::ListHeader];
        yield 'list-unsubscribe' => [[['List-Unsubscribe', '<mailto:u@x>']], null, '', LoopReason::ListHeader];
        yield 'null return path (envelope)' => [[], '<>', '', LoopReason::NullReturnPath];
        yield 'null return path (empty envelope)' => [[], '', '', LoopReason::NullReturnPath];
        yield 'null return path (header)' => [[['Return-Path', '< >']], null, '', LoopReason::NullReturnPath];
        yield 'own marker header' => [[['X-Host-Loop', 'notification']], null, '', LoopReason::OwnMarker];
        yield 'own message-id' => [[['Message-ID', '<host.issue.ab12@reply.host.test>']], null, '', LoopReason::OwnMessageId];
        yield 'own message-id, any case' => [[['message-id', '<X@Reply.Host.Test>']], null, '', LoopReason::OwnMessageId];
        yield 'from the own domain' => [[], null, 'reply+abc@reply.host.test', LoopReason::OwnDomainSender];
        yield 'from the own domain, with a name' => [[], null, 'Host <noreply@Reply.Host.Test>', LoopReason::OwnDomainSender];
    }

    /**
     * @param list<array{0: string, 1: string}> $headers
     */
    #[DataProvider('automated')]
    public function testAutomatedMail(array $headers, ?string $returnPath, string $from, LoopReason $reason): void
    {
        $marker = new LoopMarker('X-Host-Loop', '.Reply.Host.Test.');

        self::assertSame($reason, (new LoopDetector())->detect($headers, $returnPath, $from, $marker));
        self::assertTrue((new LoopDetector())->isAutomated($headers, $returnPath, $from, $marker));
    }

    public function testAPersonsReplyPasses(): void
    {
        $headers = [
            ['Auto-Submitted', 'no'],
            ['Precedence', 'first-class'],
            ['Message-ID', '<CAF123@mail.example.com>'],
            ['In-Reply-To', '<host.issue.ab12@reply.host.test>'],
            ['References', '<host.issue.ab12@reply.host.test>'],
            ['Auto-Submitted', ''],
            ['Auto-Submitted', 'no (a person (really) wrote it \\) )'],
            ['Auto-Submitted', ' No ; x=y'],
            ['Auto-Submitted', '(only a comment)'],
        ];
        $detector = new LoopDetector();

        self::assertNull($detector->detect($headers, '<alice@example.com>', 'alice@example.com', new LoopMarker('X-Host-Loop', 'reply.host.test')));
        self::assertFalse($detector->isAutomated([['Message-ID', '<x@reply.host.test>'], ['X-Host-Loop', '1']], null, 'a@reply.host.test'), 'no marker: no own-mail rules');
        self::assertFalse($detector->isAutomated([['Message-ID', '<x@reply.host.test>']], null, '', new LoopMarker()));
        self::assertSame('x-host-loop', (new LoopMarker(' X-Host-Loop '))->header);
    }
}
