<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use ArrayObject;
use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use InvalidArgumentException;
use Nowo\MailKitBundle\Concurrency\StorageConflicts;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncOptions;
use Nowo\MailKitBundle\Mailbox\Event\MailboxGrantFailedEvent;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\DeliverSentCopy;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\FetchMailboxMessage;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\ReconcileMailboxSend;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxPurgeRun;
use Nowo\MailKitBundle\Mailbox\Port\MailboxMessageIndexInterface;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingKind;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Mailbox\Value\PausedMailbox;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Sender\MailAddress;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use Nowo\MailKitBundle\Tests\Support\StatementHookMiddleware;
use Nowo\MailKitBundle\Tests\Support\StorageFailures;
use Nowo\TransactionContract\TransientStorageFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function rawurlencode;
use function str_contains;
use function str_starts_with;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * 2.20.0: a pause, by the host or by a grant failure, loses no queued fetch and no sent copy, however long it lasts. The
 * ids wait in `mail_kit_mailbox_held` and the sweep after the resume queues them again with their origin; an unknown or
 * disconnected mailbox drops them. A cursor lost during a long pause resyncs from the last complete sweep.
 */
final class MailboxPauseKeepsWorkTest extends TestCase
{
    use MailboxHarness;

    private const KEY = 'pause-key-0000001';

    private MailboxId $ana;

    /** Whether build() uses a database file: it outlives a closed connection, a memory database does not. */
    private bool $onFile = false;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->ana = new MailboxId('mbx-ana');
        $this->build();
    }

    protected function tearDown(): void
    {
        $this->mailboxConnection->close();
        foreach ($this->files as $file) {
            @unlink($file);
        }
    }

    /**
     * @return iterable<string, array{Closure(self): void, Closure(self): void, MailboxStatus}>
     */
    public static function pauses(): iterable
    {
        yield 'by the host' => [
            static function (self $test): void {
                $test->engine->pause($test->ana);
            },
            static function (self $test): void {
            },
            MailboxStatus::PausedByHost,
        ];
        yield 'by the host, in the directory' => [
            static function (self $test): void {
                $test->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox'], true));
            },
            static function (self $test): void {
                $test->ports->add(MemoryMailboxPorts::settings());
            },
            MailboxStatus::PausedByHost,
        ];
        yield 'by a grant failure that a fetch finds' => [
            static function (self $test): void {
                $test->ports->revoked['mbx-ana'] = GrantFailureReason::Revoked;
            },
            static function (self $test): void {
                unset($test->ports->revoked['mbx-ana']);
            },
            MailboxStatus::PausedGrant,
        ];
    }

    /**
     * @param Closure(self): void $pause
     * @param Closure(self): void $repair
     */
    #[DataProvider('pauses')]
    public function testEveryQueuedFetchArrivesAfterTheResume(Closure $pause, Closure $repair, MailboxStatus $status): void
    {
        $this->sweepThree();
        $pause($this);
        self::assertSame([], $this->drain());
        self::assertSame([], $this->ports->stored);
        self::assertSame($status, $this->engine->status($this->ana)->status);
        self::assertSame(['m1', 'm2', 'm3'], $this->heldIds());
        self::assertCount($status === MailboxStatus::PausedGrant ? 1 : 0, $this->events->of(MailboxGrantFailedEvent::class));

        $this->clock->sleep(20 * 86_400);
        $repair($this);
        self::assertSame(MailboxStatus::Active, $this->engine->resume($this->ana)->status);
        self::assertSame([], $this->drain());
        self::assertSame(["mbx-ana\nm1", "mbx-ana\nm2", "mbx-ana\nm3"], array_keys($this->ports->stored));
        self::assertSame([], $this->ports->duplicates);
        self::assertSame([], $this->heldIds());
        foreach ($this->ports->stored as $message) {
            self::assertSame([MessageOrigin::Sync, 'inbox'], [$message->origin, $message->folder->key]);
        }
    }

    public function testAResumeWhileTheGrantStillFailsPausesAgainAndKeepsTheMessages(): void
    {
        $this->sweepThree();
        $this->ports->revoked['mbx-ana'] = GrantFailureReason::Revoked;
        self::assertSame([], $this->drain());
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);

        // Resumed without a repair: the first replayed fetch finds the grant failure again.
        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);
        self::assertSame(['m1', 'm2', 'm3'], $this->heldIds());
        self::assertSame([], $this->ports->stored);
        self::assertCount(2, $this->events->of(MailboxGrantFailedEvent::class));

        unset($this->ports->revoked['mbx-ana']);
        self::assertSame(MailboxStatus::Active, $this->engine->resume($this->ana)->status);
        self::assertSame([], $this->drain());
        self::assertSame(["mbx-ana\nm1", "mbx-ana\nm2", "mbx-ana\nm3"], array_keys($this->ports->stored));
        self::assertSame([], $this->heldIds());
    }

    public function testAResyncedMessageKeepsItsOrigin(): void
    {
        $this->graph->messages['m1'] = MailboxGraphFake::message('m1');
        $this->engine->pause($this->ana);
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1', MessageOrigin::Resync->value));
        $this->drain();
        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame(MessageOrigin::Resync, $this->ports->stored["mbx-ana\nm1"]->origin);
    }

    /**
     * @return iterable<string, array{bool, list<string>}>
     */
    public static function copies(): iterable
    {
        yield 'host pause, Sent Items not followed' => [false, ['inbox']];
        yield 'host pause, Sent Items followed' => [false, ['inbox', 'sentitems']];
        yield 'grant failure, Sent Items not followed' => [true, ['inbox']];
    }

    /**
     * @param list<string> $folders
     */
    #[DataProvider('copies')]
    public function testASentCopySurvivesAPauseLongerThanTheRetentionOfItsSend(bool $grant, array $folders): void
    {
        $this->build(folders: $folders);
        $this->sender->send($this->ana, new OutgoingMailboxMail(OutgoingKind::New, null, [new MailAddress('pedro@example.org', 'Pedro')], [], [], 'Plan', 'Hello', null, [], self::KEY, onBehalfOf: new OnBehalfOf('u-1', 'Ana Ruiz')));
        self::assertInstanceOf(DeliverSentCopy::class, $this->bus->messages[0]);
        if ($grant) {
            $this->ports->revoked['mbx-ana'] = GrantFailureReason::Revoked;
        } else {
            $this->engine->pause($this->ana);
        }
        self::assertSame([], $this->drain());
        self::assertSame(['DRAFT-1'], $this->heldIds());

        $this->clock->sleep(30 * 86_400);
        $before = $this->clock->now()->getTimestamp() - 7 * 86_400;
        self::assertSame(0, $this->mailboxStore->purgeSends($before), 'the copy needs its send row');
        unset($this->ports->revoked['mbx-ana']);
        $this->engine->resume($this->ana);
        // A purge between the release and the delivery: the retention of the send started again.
        $this->bus->messages = [];
        $this->engine->sweepFolder($this->ana, $folders[0]);
        if ($this->heldIds() !== []) {
            $this->engine->sweepFolder($this->ana, 'sentitems');
        }
        self::assertSame([], $this->heldIds());
        self::assertSame(0, $this->mailboxStore->purgeSends($before), 'the copy is still in the queue');
        self::assertSame([], $this->drain());
        $copy = $this->ports->stored["mbx-ana\nDRAFT-1"];
        self::assertSame([MessageOrigin::SentCopy, 'sentitems'], [$copy->origin, $copy->folder->key]);
        self::assertEquals(new OnBehalfOf('u-1', 'Ana Ruiz'), $copy->onBehalfOf);
        $this->clock->sleep(8 * 86_400);
        self::assertSame(1, $this->mailboxStore->purgeSends($this->clock->now()->getTimestamp() - 7 * 86_400), 'nothing keeps it now');
    }

    public function testAGrantFailureInsideAHostTransactionCommitsThePauseAndTheMessage(): void
    {
        $this->ports->revoked['mbx-ana'] = GrantFailureReason::Revoked;
        $this->mailboxConnection->beginTransaction();
        $this->handler->fetch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        $this->mailboxConnection->commit();
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);
        self::assertSame(['m1'], $this->heldIds());
    }

    public function testASweepQueuesALimitedNumberAndGoesOnInTheNext(): void
    {
        $this->build(new MailboxSyncOptions(pageSize: 2, maxPagesPerRun: 2));
        $this->holdFive();
        $this->engine->resume($this->ana);
        $this->bus->messages = [];
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertCount(4, $this->queued(FetchMailboxMessage::class));
        self::assertCount(1, $this->queued(SyncMailboxFolder::class), 'one more sweep for the rest');
        self::assertCount(1, $this->heldIds());
        self::assertSame([], $this->drain());
        self::assertCount(5, $this->ports->stored);
        self::assertSame([], $this->heldIds());
    }

    public function testASecondPauseDuringTheReleaseLosesNothing(): void
    {
        $this->build(new MailboxSyncOptions(pageSize: 1, maxPagesPerRun: 20));
        $this->holdFive();
        $this->engine->resume($this->ana);
        $this->bus->messages = [];
        $this->bus->before   = function (object $message): void {
            if ($message instanceof FetchMailboxMessage) {
                $this->engine->pause($this->ana);
            }
        };
        $this->engine->sweepFolder($this->ana, 'inbox');
        $this->bus->before = null;
        self::assertCount(1, $this->queued(FetchMailboxMessage::class), 'the release stops at the new pause');
        $this->drain();
        self::assertSame([], $this->ports->stored);
        self::assertCount(5, $this->heldIds());

        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertCount(5, $this->ports->stored);
        self::assertSame([], $this->ports->duplicates);
    }

    public function testAMessageHeldAgainBeforeItsRowIsDeletedIsKept(): void
    {
        $this->graph->messages['m1'] = MailboxGraphFake::message('m1');
        self::assertTrue($this->mailboxStore->hold($this->ana, 'inbox', 'm1', MessageOrigin::Sync));
        $this->bus->before = function (object $message): void {
            if ($message instanceof FetchMailboxMessage) {
                // A worker took it at once and met a new pause.
                $this->mailboxStore->hold($this->ana, 'inbox', 'm1', MessageOrigin::Sync);
            }
        };
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertSame(['m1'], $this->heldIds());
    }

    public function testADispatchThatFailsKeepsTheMessage(): void
    {
        self::assertTrue($this->mailboxStore->hold($this->ana, 'inbox', 'm1', MessageOrigin::Sync));
        $this->bus->before = static function (object $message): void {
            if ($message instanceof FetchMailboxMessage) {
                throw new RuntimeException('transport down');
            }
        };

        try {
            $this->engine->sweepFolder($this->ana, 'inbox');
            self::fail('The transport is down.');
        } catch (RuntimeException $failure) {
            self::assertSame('transport down', $failure->getMessage());
        }
        self::assertSame(['m1'], $this->heldIds());
    }

    public function testADisconnectedOrUnknownMailboxDropsTheWork(): void
    {
        // Disconnected during the pause: its ids go with it, and what is still queued is dropped.
        $this->sweepThree();
        $this->engine->pause($this->ana);
        $this->drain(1);
        self::assertCount(1, $this->heldIds());
        $this->engine->disconnect($this->ana);
        self::assertSame([], $this->heldIds());
        self::assertSame([], $this->drain());
        self::assertSame([], $this->heldIds());

        // Never started.
        $this->bus->dispatch(new FetchMailboxMessage('nobody', 'inbox', 'm1'));
        $this->bus->dispatch(new DeliverSentCopy('nobody', 'm1'));
        self::assertSame([], $this->drain());
        self::assertSame([], $this->heldIds());
        self::assertFalse($this->mailboxStore->hold(new MailboxId('nobody'), 'inbox', 'm1', MessageOrigin::Sync));
        self::assertSame([], $this->ports->stored);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function transactions(): iterable
    {
        yield 'on its own' => [false];
        yield 'inside a transaction of the host' => [true];
    }

    #[DataProvider('transactions')]
    public function testALockConflictOfADisconnectIsATransientStorageFailure(bool $inTransaction): void
    {
        $conflict = $this->conflictOn('DELETE FROM mail_kit_mailbox WHERE');
        self::assertTrue($this->mailboxStore->hold($this->ana, 'inbox', 'm1', MessageOrigin::Sync));
        $conflict['on'] = true;
        $failure        = $this->failureOf(fn (): mixed => $this->engine->disconnect($this->ana), $inTransaction);
        self::assertInstanceOf(TransientStorageFailure::class, $failure);
        self::assertInstanceOf(DriverException::class, $failure->getPrevious());
        self::assertSame(['m1'], $this->heldIds());
        self::assertNotSame([], $this->mailboxStore->cursors($this->ana), 'nothing was deleted');

        $conflict['on'] = false;
        $this->engine->disconnect($this->ana);
        self::assertSame([], $this->heldIds());
    }

    public function testADisconnectThatFailsInTheDraftPurgeCountsTheMailboxAsNotRead(): void
    {
        // The directory no longer knows the mailbox and its disconnect meets a lock conflict: nothing is deleted this run.
        $conflict = $this->conflictOn('DELETE FROM mail_kit_mailbox WHERE');
        $this->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'key-left-0000001', 'h', 'released', 't', 'LEFT-1', 1, 0, 0, 0)");
        $this->ports->mailboxes = [];
        $conflict['on']         = true;

        $run = new MailboxPurgeRun();
        self::assertSame(0, $this->sender->purgeOrphanDrafts(2_000_000_000, $run));
        self::assertSame(1, $run->failed());
        self::assertTrue($this->mailboxStore->knowsMailbox($this->ana));
        self::assertSame(1, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_send'));

        $conflict['on'] = false;
        $run            = new MailboxPurgeRun();
        self::assertSame(0, $this->sender->purgeOrphanDrafts(2_000_000_000, $run));
        self::assertSame(0, $run->failed());
        self::assertFalse($this->mailboxStore->knowsMailbox($this->ana));
    }

    public function testAHoldThatNeverGetsItsRowFailsSoMessengerRetries(): void
    {
        // The row exists, so each insert fails, and each update finds nothing to change (a row deleted in between).
        $this->build();
        self::assertTrue($this->mailboxStore->hold($this->ana, 'inbox', 'm1', MessageOrigin::Sync));
        $this->mailboxConnection->executeStatement('CREATE TRIGGER mk_held_gone BEFORE UPDATE ON mail_kit_mailbox_held BEGIN SELECT RAISE(IGNORE); END');

        try {
            $this->mailboxStore->hold($this->ana, 'inbox', 'm1', MessageOrigin::Sync);
            self::fail('The hold should fail.');
        } catch (RuntimeException $failure) {
            self::assertSame('The held mailbox message changed under every try.', $failure->getMessage());
        }
        self::assertSame(['m1'], $this->heldIds());
    }

    #[DataProvider('transactions')]
    public function testALockConflictOfAPauseIsATransientStorageFailure(bool $inTransaction): void
    {
        $conflict       = $this->conflictOn('UPDATE mail_kit_mailbox SET status');
        $conflict['on'] = true;
        $failure        = $this->failureOf(fn (): mixed => $this->engine->pause($this->ana), $inTransaction);
        self::assertInstanceOf(TransientStorageFailure::class, $failure);
        self::assertInstanceOf(DriverException::class, $failure->getPrevious());
        self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status);

        $conflict['on'] = false;
        self::assertSame(MailboxStatus::PausedByHost, $this->engine->pause($this->ana)->status);
    }

    #[DataProvider('transactions')]
    public function testAConflictOfTheTokenProviderOrTheObserverStopsADisconnect(bool $inTransaction): void
    {
        self::assertNotSame([], $this->mailboxStore->subscriptions($this->ana));
        $this->ports->tokenOverride = static fn (): never => throw StorageFailures::deadlock();
        $failure                    = $this->failureOf(fn (): mixed => $this->engine->disconnect($this->ana), $inTransaction);
        self::assertInstanceOf(TransientStorageFailure::class, $failure);
        self::assertInstanceOf(DeadlockException::class, $failure->getPrevious());
        self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status, 'no row was deleted');

        $this->ports->tokenOverride = null;
        $this->ports->beforeCalled  = static fn (): never => throw StorageFailures::deadlock();
        self::assertInstanceOf(TransientStorageFailure::class, $this->failureOf(fn (): mixed => $this->engine->disconnect($this->ana), $inTransaction));
        self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status);

        // Any other failure of theirs is still best effort.
        $this->ports->beforeCalled = static fn (): never => throw new RuntimeException('metering is down');
        self::assertFalse($this->engine->disconnect($this->ana)->remoteCleanupFailed, 'already deleted at the provider: the same as deleted');
        self::assertSame(MailboxStatus::Unknown, $this->engine->status($this->ana)->status);
    }

    /**
     * @return iterable<string, array{Closure(self): void, Closure(self): mixed}>
     */
    public static function hostCode(): iterable
    {
        yield 'the observer in a sweep' => [
            static function (self $test): void {
                $test->ports->beforeCalled = $test->conflict(...);
            },
            static function (self $test): void {
                $test->engine->sweepFolder($test->ana, 'inbox');
            },
        ];
        yield 'the message index in a sweep' => [
            static function (self $test): void {
                $index = new class($test->conflict(...)) implements MailboxMessageIndexInterface {
                    public function __construct(private readonly Closure $conflict)
                    {
                    }

                    public function contains(MailboxId $mailbox, FolderRef $folder, array $messages): array
                    {
                        return ($this->conflict)();
                    }
                };
                $test->build(index: $index);
                $test->graph->after['inbox'] = [['id' => 'm1']];
            },
            static function (self $test): void {
                $test->engine->sweepFolder($test->ana, 'inbox');
            },
        ];
        yield 'the directory while a message is held' => [
            static function (self $test): void {
                $test->engine->pause($test->ana);
                $test->ports->beforeMailbox = $test->conflict(...);
            },
            static function (self $test): void {
                $test->engine->fetchMessage($test->ana, 'inbox', new ProviderMessageId('m1'), MessageOrigin::Sync);
            },
        ];
        yield 'the token provider in a round of renewals' => [
            static function (self $test): void {
                $test->ports->tokenOverride = $test->conflict(...);
            },
            static fn (self $test): mixed => $test->engine->renewAll(),
        ];
        yield 'the directory in a round of sweeps' => [
            static function (self $test): void {
                $ben = new MailboxId('mbx-ben');
                $test->ports->add(MemoryMailboxPorts::settings('mbx-ben', 'ben@example.com'));
                $test->mailboxStore->insertMailbox($ben, MailboxProvider::Graph);
                $test->ports->beforeMailbox = static fn (MailboxId $id): mixed => $id->value === 'mbx-ben' ? $test->conflict() : null;
            },
            static fn (self $test): mixed => $test->engine->sweepAll(),
        ];
        yield 'the transport in a round of sweeps' => [
            static function (self $test): void {
                $test->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox', 'archive']));
                $test->bus->before = static fn (object $message): mixed => $message instanceof SyncMailboxFolder && $message->folderKey === 'archive' ? $test->conflict() : null;
            },
            static fn (self $test): mixed => $test->engine->sweepAll(),
        ];
        yield 'the transport in a resume' => [
            static function (self $test): void {
                $test->mailboxConnection->executeStatement("INSERT INTO mail_kit_mailbox_send (mailbox_id, idempotency_key, payload_hash, status, claim_token, provider_message_id, attempts, row_version, claimed_at, updated_at) VALUES ('mbx-ana', 'key-open-0000001', 'h', 'sending', 't', 'OPEN-1', 1, 0, 0, 0)");
                $test->bus->before = static fn (object $message): mixed => $message instanceof ReconcileMailboxSend ? $test->conflict() : null;
            },
            static fn (self $test): mixed => $test->engine->resume($test->ana),
        ];
    }

    /**
     * MySQL ends the whole transaction on a deadlock: going on would commit only what follows.
     *
     * @param Closure(self): void $arrange
     * @param Closure(self): mixed $act
     */
    #[DataProvider('hostCode')]
    public function testAConflictOfHostCodeIsNotHiddenInsideATransaction(Closure $arrange, Closure $act): void
    {
        $arrange($this);
        $failure = $this->failureOf(fn (): mixed => $act($this), true);
        self::assertInstanceOf(Throwable::class, $failure);
        self::assertTrue(StorageConflicts::isConflict($failure));
        self::assertNull($this->failureOf(fn (): mixed => $act($this), false), 'outside a transaction it is best effort, as before');
    }

    /**
     * As after a real deadlock under a savepoint: the code that met it closed the connection, so no transaction is active
     * when the engine sees the failure.
     *
     * @param Closure(self): void $arrange
     * @param Closure(self): mixed $act
     */
    #[DataProvider('hostCode')]
    public function testAConflictThatClosedTheConnectionIsNotHiddenEither(Closure $arrange, Closure $act): void
    {
        $this->onFile = true;
        $this->build();
        $arrange($this);
        $failure = $this->failureOf(fn (): mixed => $act($this), true);
        self::assertInstanceOf(TransientStorageFailure::class, $failure);
    }

    public function testAPausedMailboxGoneFromTheDirectoryIsDisconnected(): void
    {
        $this->sweepThree();
        $this->engine->pause($this->ana);
        $this->drain(1);
        $this->ports->mailboxes = [];
        self::assertSame([], $this->drain());
        self::assertSame(MailboxStatus::Unknown, $this->engine->status($this->ana)->status);
        self::assertSame([], $this->heldIds());
    }

    public function testADirectoryThatFailsDuringThePauseKeepsTheWork(): void
    {
        $this->sweepThree();
        $this->engine->pause($this->ana);
        $this->ports->beforeMailbox = static fn (): never => throw new RuntimeException('directory down');
        self::assertSame([], $this->drain());
        self::assertSame(['m1', 'm2', 'm3'], $this->heldIds());
    }

    public function testAFolderNoLongerFollowedDropsItsWork(): void
    {
        $this->sweepThree();
        $this->engine->pause($this->ana);
        $this->drain();
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['archive']));
        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame([], $this->heldIds());
        self::assertSame([], $this->ports->stored);
    }

    public function testAnotherAccountAfterTheResumeReleasesNothing(): void
    {
        $this->sweepThree();
        $this->engine->pause($this->ana);
        $this->drain();
        $this->graph->account = ['id' => 'someone-else', 'mail' => 'ana@example.com'];
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->resume($this->ana)->status);
        self::assertSame([], $this->drain());
        self::assertSame([], $this->ports->stored);
        self::assertSame(['m1', 'm2', 'm3'], $this->heldIds());

        // The same when the token changes between the resume and the sweep.
        $this->graph->account = ['id' => MailboxGraphFake::ACCOUNT_ID, 'mail' => 'ana@example.com'];
        $this->engine->resume($this->ana);
        $this->graph->account = ['id' => 'someone-else', 'mail' => 'ana@example.com'];
        self::assertSame([], $this->drain());
        self::assertSame([], $this->ports->stored);
        self::assertSame(['m1', 'm2', 'm3'], $this->heldIds());
    }

    public function testWithoutTheTableTheLossIsLoggedAndTheRestWorks(): void
    {
        $this->sweepThree();
        $this->mailboxConnection->executeStatement('DROP TABLE mail_kit_mailbox_held');
        $this->engine->pause($this->ana);
        self::assertSame([], $this->drain());
        self::assertCount(3, array_filter($this->log->records, static fn (array $record): bool => str_contains($record['message'], 'Mailbox message lost') && $record['level'] === 'warning'));
        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status);
        self::assertSame(0, $this->mailboxStore->purgeSends($this->clock->now()->getTimestamp()));
        self::assertGreaterThan(0, $this->engine->disconnect($this->ana)->rowsDeleted);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function lengths(): iterable
    {
        yield 'shorter than the resync window' => [86_400, '2026-11-17T12:00:00Z'];
        yield 'longer: one hour before the last complete sweep' => [21 * 86_400, '2026-11-23T11:00:00Z'];
        yield 'longer than the longest first-sync window' => [200 * 86_400, '2027-03-13T12:00:00Z'];
    }

    #[DataProvider('lengths')]
    public function testACursorLostDuringAPauseResyncsFromTheLastCompleteSweep(int $seconds, string $since): void
    {
        $this->engine->pause($this->ana);
        $this->clock->sleep($seconds);
        $this->graph->requests = [];
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'deltatoken') ? MailboxGraphFake::json(['error' => ['code' => 'syncStateNotFound']], 410) : null;
        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertCount(1, $this->graph->matching(rawurlencode('receivedDateTime ge ' . $since)));
        self::assertSame($seconds > 90 * 86_400, $this->log->has('does not reach its last complete sweep'));
    }

    public function testACursorLostDuringTheFirstImportStartsItsWindowAgain(): void
    {
        $this->harness(new MailboxSyncOptions(maxPagesPerRun: 1));
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox'], false, 'P30D'));
        $this->graph->delta['inbox'] = [[['id' => 'm1']], [['id' => 'm2']]];
        $this->graph->messages['m1'] = MailboxGraphFake::message('m1');
        $this->graph->messages['m2'] = MailboxGraphFake::message('m2');
        $this->engine->start($this->ana);
        $this->bus->messages = [];
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertNull($this->mailboxStore->lastCompleteSweep($this->ana, 'inbox'));

        $this->engine->pause($this->ana);
        self::assertSame([], $this->drain());
        $this->clock->sleep(20 * 86_400);
        $this->graph->requests       = [];
        $this->graph->delta['inbox'] = [[['id' => 'm1'], ['id' => 'm2']]];
        $this->graph->override       = static fn (string $method, string $path): ?MockResponse => str_contains($path, 'skiptoken') ? MailboxGraphFake::json(['error' => ['code' => 'syncStateNotFound']], 410) : null;
        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertCount(1, $this->graph->matching(rawurlencode('receivedDateTime ge 2026-11-13T12:00:00Z')), 'thirty days, not the seven of the resync window');
        self::assertSame(["mbx-ana\nm1", "mbx-ana\nm2"], array_keys($this->ports->stored));
        self::assertFalse($this->log->has('does not reach its last complete sweep'));
    }

    public function testWorkOfAProviderThatIsNotEnabledWaitsWithAWarning(): void
    {
        $this->sweepThree();
        $this->ports->add(new MailboxSettings($this->ana, MailboxProvider::Imap, 'ana@example.com', [FolderRef::inbox()]));
        self::assertSame([], $this->drain());
        self::assertSame(['m1', 'm2', 'm3'], $this->heldIds());
        self::assertTrue($this->log->has('Mailbox message waits: the provider of the mailbox is not enabled.'));

        $this->ports->add(MemoryMailboxPorts::settings());
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertCount(3, $this->ports->stored);
    }

    public function testAResyncThatEndsBeforeItsFirstPageGoesOnAsOne(): void
    {
        $this->engine->pause($this->ana);
        $this->clock->sleep(21 * 86_400);
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/delta') ? MailboxGraphFake::json(['error' => ['code' => 'x']], str_contains($path, 'deltatoken') ? 410 : 503) : null;
        $this->engine->resume($this->ana);
        self::assertSame([], $this->drain());
        self::assertNull($this->mailboxStore->cursor($this->ana, 'inbox')['cursor'] ?? null);

        $this->graph->override       = null;
        $this->graph->requests       = [];
        $this->graph->delta['inbox'] = [[['id' => 'm9']]];
        $this->graph->messages['m9'] = MailboxGraphFake::message('m9');
        $this->engine->sweepAll();
        self::assertSame([], $this->drain());
        self::assertCount(1, $this->graph->matching(rawurlencode('receivedDateTime ge 2026-11-23T11:00:00Z')));
        self::assertSame(MessageOrigin::Resync, $this->ports->stored["mbx-ana\nm9"]->origin);
    }

    public function testThePausedMailboxesAreListedInPages(): void
    {
        $at = $this->clock->now()->getTimestamp();
        foreach (['mbx-c', 'mbx-a', 'mbx-b', 'mbx-grant'] as $id) {
            $this->mailboxStore->insertMailbox(new MailboxId($id), MailboxProvider::Graph);
        }
        $this->clock->sleep(60);
        foreach (['mbx-c', 'mbx-a', 'mbx-b'] as $id) {
            $this->mailboxStore->pauseByHost(new MailboxId($id));
        }
        $this->mailboxStore->pauseGrant(new MailboxId('mbx-grant'), GrantFailureReason::Revoked);
        $this->clock->sleep(3600);
        $this->mailboxStore->pauseByHost(new MailboxId('mbx-a'));

        $first = $this->mailboxStore->paused(limit: 2);
        self::assertSame(['mbx-a', 'mbx-b'], array_map(static fn (PausedMailbox $paused): string => $paused->mailbox->value, $first));
        self::assertSame([MailboxStatus::PausedByHost, $at + 60], [$first[0]->status, $first[0]->since->getTimestamp()], 'since the pause, not since the last call');
        self::assertSame(['mbx-c'], array_map(static fn (PausedMailbox $paused): string => $paused->mailbox->value, $this->mailboxStore->paused(after: $first[1]->mailbox, limit: 2)));
        self::assertSame(['mbx-grant'], array_map(static fn (PausedMailbox $paused): string => $paused->mailbox->value, $this->mailboxStore->paused(MailboxStatus::PausedGrant)));
    }

    /**
     * @return iterable<string, array{MailboxStatus, int}>
     */
    public static function badQuestions(): iterable
    {
        yield 'not a pause' => [MailboxStatus::Active, 10];
        yield 'no rows' => [MailboxStatus::PausedByHost, 0];
        yield 'too many' => [MailboxStatus::PausedByHost, 501];
    }

    #[DataProvider('badQuestions')]
    public function testTheListRefusesAnotherStatusOrLimit(MailboxStatus $status, int $limit): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->mailboxStore->paused($status, null, $limit);
    }

    /**
     * A started mailbox whose statements with this prefix meet a deadlock while `on` is true.
     *
     * @return ArrayObject<string, bool>
     */
    private function conflictOn(string $prefix): ArrayObject
    {
        /** @var ArrayObject<string, bool> $conflict */
        $conflict = new ArrayObject(['on' => false]);
        $this->harness(connection: DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], (new Configuration())->setMiddlewares([new StatementHookMiddleware(static function (string $sql) use ($conflict, $prefix): void {
            if ($conflict['on'] === true && str_starts_with($sql, $prefix)) {
                throw StorageFailures::deadlock();
            }
        })])));
        $this->ports->add(MemoryMailboxPorts::settings());
        $this->engine->start($this->ana);

        return $conflict;
    }

    /**
     * The storage conflict that the host's code meets; on a file database it also closes the connection.
     */
    private function conflict(): never
    {
        if ($this->onFile) {
            $this->mailboxConnection->close();

            throw TransientStorageFailure::fromPrevious(StorageFailures::deadlock());
        }

        throw StorageFailures::deadlock();
    }

    /**
     * What the call throws, on its own or inside a transaction of the host that is then rolled back.
     *
     * @param Closure(): mixed $call
     */
    private function failureOf(Closure $call, bool $inTransaction): ?Throwable
    {
        if ($inTransaction) {
            $this->mailboxConnection->beginTransaction();
        }

        try {
            $call();

            return null;
        } catch (Throwable $failure) {
            return $failure;
        } finally {
            if ($inTransaction && $this->mailboxConnection->isTransactionActive()) {
                $this->mailboxConnection->rollBack();
            }
        }
    }

    /**
     * A started mailbox with one complete, empty sweep and nothing queued.
     *
     * @param list<string> $folders
     */
    private function build(?MailboxSyncOptions $options = null, array $folders = ['inbox'], ?MailboxMessageIndexInterface $index = null): void
    {
        $connection = null;
        if ($this->onFile) {
            $this->files[] = $path = (string) tempnam(sys_get_temp_dir(), 'mk');
            $connection    = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        }
        $this->harness($options, index: $index, connection: $connection);
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', $folders));
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
    }

    /**
     * A sweep that queues three fetches and saves the cursor after them.
     */
    private function sweepThree(): void
    {
        $this->graph->after['inbox'] = [['id' => 'm1'], ['id' => 'm2'], ['id' => 'm3']];
        foreach (['m1', 'm2', 'm3'] as $id) {
            $this->graph->messages[$id] = MailboxGraphFake::message($id);
        }
        $this->engine->sweepFolder($this->ana, 'inbox');
        $this->graph->after['inbox'] = [];
        self::assertCount(3, $this->queued(FetchMailboxMessage::class));
    }

    private function holdFive(): void
    {
        $this->engine->pause($this->ana);
        foreach (['m1', 'm2', 'm3', 'm4', 'm5'] as $id) {
            $this->graph->messages[$id] = MailboxGraphFake::message($id);
            $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', $id));
        }
        self::assertSame([], $this->drain());
        self::assertCount(5, $this->heldIds());
    }

    /**
     * @return list<string>
     */
    private function heldIds(): array
    {
        return array_values(array_map('strval', $this->mailboxConnection->fetchFirstColumn('SELECT message_id FROM mail_kit_mailbox_held ORDER BY message_id')));
    }

    /**
     * @param class-string $class
     *
     * @return list<object>
     */
    private function queued(string $class): array
    {
        return array_values(array_filter($this->bus->messages, static fn (object $message): bool => $message instanceof $class));
    }
}
