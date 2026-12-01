<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use Nowo\MailKitBundle\Integration\UserKit\MailboxWritersPersonalDataEraser;
use Nowo\MailKitBundle\Integration\UserKit\MailboxWritersPersonalDataExportProvider;
use Nowo\MailKitBundle\Mailbox\Port\DefaultMailboxWriterResolver;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\UserKitBundle\PersonalData\ErasureRequest;
use PHPUnit\Framework\TestCase;
use stdClass;
use Stringable;

use function str_repeat;

/**
 * 2.11.0: the UserKit `mailbox_writers` export section and eraser over {@see MailboxWriterPersonalDataInterface}, with
 * the default writer resolver (`getId()`).
 */
final class MailboxWritersUserKitBridgeTest extends TestCase
{
    use MailboxHarness;

    public function testExportAndEraseEveryWriterIdOfTheUser(): void
    {
        $this->harness();
        $mailbox = new MailboxId('mbx-ana');
        $this->mailboxStore->insertMailbox($mailbox, MailboxProvider::Graph);
        $this->mailboxStore->recordWriter($mailbox, 'team-reply-000001', new OnBehalfOf('42', 'Ana Ruiz'));
        $this->mailboxStore->recordWriter($mailbox, 'team-reply-000002', new OnBehalfOf('43', 'Bob'));
        $user = $this->user(42);

        $export = new MailboxWritersPersonalDataExportProvider($this->mailboxStore, new DefaultMailboxWriterResolver());
        self::assertSame('mailbox_writers', $export->getSectionKey());
        self::assertTrue($export->supports(new stdClass()));
        self::assertSame([['mailbox_id' => 'mbx-ana', 'idempotency_key' => 'team-reply-000001', 'name' => 'Ana Ruiz', 'recorded_at' => '2026-11-23T12:00:00+00:00', 'provider_message_id' => null]], $export->export($user));
        self::assertSame([], $export->export(new stdClass()));

        $eraser = new MailboxWritersPersonalDataEraser($this->mailboxStore, new DefaultMailboxWriterResolver());
        self::assertSame('mailbox_writers', $eraser->getKey());
        self::assertTrue($eraser->supports($user));
        $this->mailboxConnection->beginTransaction();
        $eraser->erase(new ErasureRequest($user));
        $this->mailboxConnection->commit();
        self::assertSame([], $this->mailboxStore->exportWriter('42'));
        self::assertCount(1, $this->mailboxStore->exportWriter('43'));
    }

    public function testTheDefaultResolverUsesAnAcceptableGetId(): void
    {
        $resolver = new DefaultMailboxWriterResolver();
        self::assertSame(['42'], $resolver->writerIdsFor($this->user(42)));
        self::assertSame(['u-1'], $resolver->writerIdsFor($this->user('u-1')));
        self::assertSame(['uid-1'], $resolver->writerIdsFor($this->user(new class implements Stringable {
            public function __toString(): string
            {
                return 'uid-1';
            }
        })));
        self::assertSame([], $resolver->writerIdsFor($this->user(null)));
        self::assertSame([], $resolver->writerIdsFor($this->user(str_repeat('x', 129))));
        self::assertSame([], $resolver->writerIdsFor(new stdClass()));
    }

    private function user(mixed $id): object
    {
        return new class($id) {
            public function __construct(
                private mixed $id,
            ) {
            }

            public function getId(): mixed
            {
                return $this->id;
            }
        };
    }
}
