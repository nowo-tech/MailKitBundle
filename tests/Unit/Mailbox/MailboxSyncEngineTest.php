<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Unit\Mailbox;

use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncOptions;
use Nowo\MailKitBundle\Mailbox\Event\MailboxAttachmentUnavailableEvent;
use Nowo\MailKitBundle\Mailbox\Event\MailboxFolderSyncFailedEvent;
use Nowo\MailKitBundle\Mailbox\Event\MailboxGrantFailedEvent;
use Nowo\MailKitBundle\Mailbox\Event\MailboxResyncedEvent;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxTokenUnavailable;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\FetchMailboxMessage;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\RenewMailboxSubscriptions;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentRef;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentUnavailableReason;
use Nowo\MailKitBundle\Mailbox\Value\ExclusionDecision;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\FolderSyncState;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\MessageEnvelope;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\ProviderAttachmentId;
use Nowo\MailKitBundle\Mailbox\Value\ProviderCall;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Mailbox\Value\StoreOutcome;
use Nowo\MailKitBundle\Tests\Support\MailboxGraphFake;
use Nowo\MailKitBundle\Tests\Support\MailboxHarness;
use Nowo\MailKitBundle\Tests\Support\MemoryMailboxPorts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function str_contains;
use function str_repeat;

/**
 * 2.5.0 delegated-mailbox engine end to end on SQLite with a fake Graph and in-memory host ports: start (account
 * check, subscriptions, first sweep), sweep pages with exclusion before the fetch, removals, idempotent delivery,
 * leases and reruns, cursor loss and resync, lost leases, grant-failure pause with one event, host pause / resume,
 * renewals and lifecycle events, disconnect.
 */
final class MailboxSyncEngineTest extends TestCase
{
    use MailboxHarness;

    private MailboxId $ana;

    protected function setUp(): void
    {
        $this->harness();
        $this->ana = new MailboxId('mbx-ana');
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox', 'sentitems']));
    }

    public function testStartSyncsTheFollowedFoldersIntoTheSinkOnce(): void
    {
        $this->graph->delta['inbox'] = [
            [['id' => 'm1', 'from' => ['emailAddress' => ['address' => 'pedro@example.org']]], ['id' => 'm2', 'from' => ['emailAddress' => ['address' => 'news@spam.example']]]],
            [['id' => 'm3'], ['id' => 'm0', '@removed' => ['reason' => 'deleted']]],
        ];
        foreach (['m1', 'm2', 'm3'] as $id) {
            $this->graph->messages[$id] = MailboxGraphFake::message($id);
        }
        $this->ports->policy = static fn (MessageEnvelope $e): ExclusionDecision => $e->from?->email === 'news@spam.example' ? ExclusionDecision::exclude('spam-domain') : ExclusionDecision::keep();

        $status = $this->engine->start($this->ana);
        self::assertSame(MailboxStatus::Active, $status->status);
        self::assertSame(['inbox', 'sentitems'], array_map(static fn (FolderSyncState $f): string => $f->folder->key, $status->folders));
        self::assertNotNull($status->folders[0]->subscriptionExpiresAt);
        self::assertCount(2, $this->graph->subscribed);
        self::assertSame("me/mailFolders('sentitems')/messages", $this->graph->subscribed[1]['resource']);
        self::assertCount(2, $this->bus->messages);

        self::assertSame([], $this->drain());
        self::assertSame(['mbx-ana' . "\n" . 'm1', 'mbx-ana' . "\n" . 'm3'], array_keys($this->ports->stored));
        self::assertSame(['mbx-ana' . "\n" . 'm0' . "\n" . 'inbox' . "\n" . 'deleted'], $this->ports->removedMessages);
        self::assertCount(0, $this->graph->matching('/me/messages/m2'), 'excluded before the fetch');
        $m1 = $this->ports->stored['mbx-ana' . "\n" . 'm1'];
        self::assertSame(MessageOrigin::Sync, $m1->origin);
        self::assertSame('inbox', $m1->folder->key);
        self::assertNotNull($this->engine->status($this->ana)->folders[0]->lastCompleteSweep);

        // A notification plus the next sweep deliver m1 again: the sink answers Duplicate.
        $this->graph->after['inbox'] = [['id' => 'm1']];
        $this->engine->sweep($this->ana, FolderRef::inbox());
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        self::assertSame([], $this->drain());
        self::assertSame(['mbx-ana' . "\n" . 'm1', 'mbx-ana' . "\n" . 'm1'], $this->ports->duplicates);

        // Starting again is harmless: no new subscription, a sweep per folder.
        $this->engine->start($this->ana);
        self::assertCount(2, $this->graph->subscribed);
        $this->drain();
    }

    public function testStartGuards(): void
    {
        self::assertSame(MailboxStatus::Unknown, $this->engine->start(new MailboxId('nobody'))->status);

        $this->ports->add(MemoryMailboxPorts::settings('mbx-paused', 'ana@example.com', ['inbox'], true));
        self::assertSame(MailboxStatus::PausedByHost, $this->engine->start(new MailboxId('mbx-paused'))->status);
        self::assertSame([], $this->graph->requests);

        $this->ports->add(new MailboxSettings(new MailboxId('mbx-gmail'), MailboxProvider::Gmail, 'ana@example.com', []));

        try {
            $this->engine->start(new MailboxId('mbx-gmail'));
            self::fail('Gmail is not enabled.');
        } catch (MailboxProviderFailure $failure) {
            self::assertSame(MailboxProviderFailure::REFUSED, $failure->reason);
        }

        $this->ports->add(MemoryMailboxPorts::settings('mbx-wide', 'ana@example.com', ['inbox'], false, 'P120D'));
        $this->expectException(InvalidArgumentException::class);
        $this->engine->start(new MailboxId('mbx-wide'));
    }

    public function testTooManyFoldersIsAHostBug(): void
    {
        $this->harness(new MailboxSyncOptions(maxFolders: 1));
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox', 'archive']));
        $this->expectException(InvalidArgumentException::class);
        $this->engine->start($this->ana);
    }

    public function testAnotherAccountBehindTheTokenPausesOnce(): void
    {
        $this->graph->account = ['id' => 'pedro-id', 'mail' => 'pedro@example.org', 'userPrincipalName' => 'pedro@example.org'];
        $status               = $this->engine->start($this->ana);
        self::assertSame([MailboxStatus::PausedGrant, GrantFailureReason::AccountMismatch], [$status->status, $status->reason]);
        self::assertCount(1, $this->events->of(MailboxGrantFailedEvent::class));
        self::assertSame([], $this->graph->subscribed);

        // The right address but another account than the one first bound.
        $this->graph->account = ['id' => MailboxGraphFake::ACCOUNT_ID, 'mail' => 'ana@example.com'];
        self::assertSame(MailboxStatus::Active, $this->engine->resume($this->ana)->status);
        $this->graph->account = ['id' => 'someone-else', 'mail' => 'ana@example.com'];
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->resume($this->ana)->status);
        self::assertCount(2, $this->events->of(MailboxGrantFailedEvent::class));
    }

    public function testARevokedGrantPausesWithOneEventAndNothingRetries(): void
    {
        $this->engine->start($this->ana);
        $this->bus->messages             = [];
        $this->ports->revoked['mbx-ana'] = GrantFailureReason::Revoked;
        $this->bus->dispatch(new SyncMailboxFolder('mbx-ana', 'inbox'));
        $this->bus->dispatch(new SyncMailboxFolder('mbx-ana', 'sentitems'));
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        $failures = $this->drain();

        self::assertSame([], $failures, 'the first message is acknowledged after the pause, the others are dropped on the status check');
        self::assertTrue($this->log->has('Mailbox message acknowledged: the grant failed'));
        self::assertCount(1, $this->events->of(MailboxGrantFailedEvent::class));
        self::assertSame(GrantFailureReason::Revoked, $this->events->of(MailboxGrantFailedEvent::class)[0]->reason);
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->status($this->ana)->status);
        self::assertTrue($this->log->has('Mailbox paused: the grant failed'));

        // Start on a paused mailbox does nothing; resume after the reconnect continues.
        self::assertSame(MailboxStatus::PausedGrant, $this->engine->start($this->ana)->status);
        unset($this->ports->revoked['mbx-ana']);
        self::assertSame(MailboxStatus::Active, $this->engine->resume($this->ana)->status);
        self::assertSame([], $this->drain());

        // A grant failure while starting is reported in the status.
        $this->ports->revoked['mbx-ana'] = GrantFailureReason::ConsentMissing;
        $this->engine->pause($this->ana);
        $status = $this->engine->resume($this->ana);
        self::assertSame([MailboxStatus::PausedGrant, GrantFailureReason::ConsentMissing], [$status->status, $status->reason]);
    }

    public function testHostPauseResumeAndDirectoryChanges(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        self::assertSame(MailboxStatus::PausedByHost, $this->engine->pause($this->ana)->status);
        self::assertTrue($this->log->has('Mailbox paused by the host.'));
        self::assertSame(MailboxStatus::PausedByHost, $this->engine->pause($this->ana)->status);
        $this->engine->sweep($this->ana);
        self::assertSame([], $this->bus->messages, 'no sweep for a paused mailbox');
        $this->bus->dispatch(new SyncMailboxFolder('mbx-ana', 'inbox'));
        $before = count($this->graph->requests);
        $this->drain();
        self::assertCount($before, $this->graph->requests);

        self::assertSame(MailboxStatus::Active, $this->engine->resume($this->ana)->status);
        $this->drain();

        // The directory pauses it: the next message pauses it here.
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox'], true));
        $this->bus->dispatch(new SyncMailboxFolder('mbx-ana', 'inbox'));
        $this->drain();
        self::assertSame(MailboxStatus::PausedByHost, $this->engine->status($this->ana)->status);
        self::assertSame(MailboxStatus::PausedByHost, $this->engine->resume($this->ana)->status);

        // Resume of a mailbox MailKit never saw starts it; the directory forgot it: its rows go.
        $this->ports->add(MemoryMailboxPorts::settings('mbx-new', 'ana@example.com'));
        self::assertSame(MailboxStatus::Active, $this->engine->resume(new MailboxId('mbx-new'))->status);
        unset($this->ports->mailboxes['mbx-new']);
        self::assertSame(MailboxStatus::Unknown, $this->engine->resume(new MailboxId('mbx-new'))->status);
        $this->engine->start(new MailboxId('mbx-new'));
        self::assertSame('unknown', $this->engine->status(new MailboxId('mbx-new'))->status->value);
    }

    public function testSweepEnqueuesOnlyFollowedFolders(): void
    {
        $this->engine->start($this->ana);
        $this->bus->messages = [];
        $this->engine->sweep($this->ana, new FolderRef('archive'));
        self::assertSame([], $this->bus->messages);
        $this->engine->sweep($this->ana);
        self::assertCount(2, $this->bus->messages);
        self::assertSame(2, $this->engine->sweepAll());
        $this->ports->add(MemoryMailboxPorts::settings('mbx-other', 'other@example.com'));
        self::assertSame(2, $this->engine->sweepAll(), 'a mailbox never started is not swept');
    }

    public function testABusyFolderAsksItsHolderForOneMoreSweep(): void
    {
        $this->engine->start($this->ana);
        $this->bus->messages = [];
        $this->mailboxStore->acquireLease($this->ana, 'inbox', 'other-worker', 120);
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertSame([], $this->graph->matching('/delta'));
        self::assertSame('1', (string) $this->mailboxConnection->fetchOne("SELECT rerun FROM mail_kit_mailbox_cursor WHERE folder_key = 'inbox'"));

        // The holder finishes and sees the rerun: one more sweep is enqueued.
        $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_cursor SET lease_until = 0 WHERE folder_key = 'inbox'");
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertCount(0, $this->bus->messages, 'the lease clears rerun when taken');
        $this->mailboxStore->requestRerun($this->ana, 'inbox');
        $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_cursor SET lease_until = 0 WHERE folder_key = 'inbox'");
        $this->graph->override = function (string $method, string $path): ?MockResponse {
            if (str_contains($path, '/delta')) {
                $this->mailboxStore->requestRerun($this->ana, 'inbox');
            }

            return null;
        };
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertEquals([new SyncMailboxFolder('mbx-ana', 'inbox')], $this->bus->messages);
    }

    public function testALongBacklogContinuesInAnotherSweep(): void
    {
        $this->harness(new MailboxSyncOptions(maxPagesPerRun: 1));
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox'], false, 'P30D'));
        $this->graph->delta['inbox'] = [[['id' => 'm1']], [['id' => 'm2']]];
        $this->graph->messages       = ['m1' => MailboxGraphFake::message('m1'), 'm2' => MailboxGraphFake::message('m2')];
        $this->engine->start($this->ana);
        self::assertSame([], $this->graph->subscribed, 'no notification URL: sweep only');
        self::assertSame([], $this->drain());
        self::assertCount(2, $this->ports->stored);
        self::assertStringContainsString('receivedDateTime%20ge%202026-10-24T12%3A00%3A00Z', $this->graph->matching('/delta')[0]['url']);
    }

    public function testALostCursorResyncsFromTheResyncWindow(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        $expired               = 0;
        $this->graph->override = static function (string $method, string $path) use (&$expired): ?MockResponse {
            if (str_contains($path, 'deltatoken') && $expired < 2) {
                ++$expired;

                return MailboxGraphFake::json(['error' => ['code' => 'syncStateNotFound']], 410);
            }

            return null;
        };
        $this->graph->delta['inbox'] = [[['id' => 'm1']]];
        $this->graph->messages['m1'] = MailboxGraphFake::message('m1');
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertCount(1, $this->events->of(MailboxResyncedEvent::class));
        self::assertEquals([new FetchMailboxMessage('mbx-ana', 'inbox', 'm1', MessageOrigin::Resync->value)], $this->bus->messages);
        self::assertSame([], $this->drain());
        self::assertSame(MessageOrigin::Resync, $this->ports->stored['mbx-ana' . "\n" . 'm1']->origin);

        // A second expiry right after the resync ends the run (the next sweep tries again).
        $expired               = 0;
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/delta') ? MailboxGraphFake::json(['error' => ['code' => 'resyncRequired']], 410) : null;
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertCount(2, $this->events->of(MailboxResyncedEvent::class));
        self::assertSame(['cursor' => null, 'version' => 4], $this->mailboxStore->cursor($this->ana, 'inbox'));
    }

    public function testALostLeaseStopsTheRunWithoutWriting(): void
    {
        $this->engine->start($this->ana);
        $this->bus->messages         = [];
        $this->graph->delta['inbox'] = [[['id' => 'm1']], [['id' => 'm2']]];
        $this->graph->override       = function (string $method, string $path): ?MockResponse {
            if (str_contains($path, '/delta')) {
                $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_cursor SET lease_owner = 'thief' WHERE folder_key = 'inbox'");
            }

            return null;
        };
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertSame(['cursor' => null, 'version' => 0], $this->mailboxStore->cursor($this->ana, 'inbox'));
        self::assertCount(1, $this->graph->matching('/delta'));
        // A cursor lost while another worker holds the folder is not cleared either.
        $this->mailboxStore->advanceCursor($this->ana, 'inbox', 'thief', 0, MailboxGraphFake::BASE . "/me/mailFolders('inbox')/messages/delta?\$deltatoken=done", 120, true);
        $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_cursor SET lease_owner = NULL, lease_until = NULL WHERE folder_key = 'inbox'");
        $this->graph->override = function (string $method, string $path): ?MockResponse {
            if (!str_contains($path, '/delta')) {
                return null;
            }
            $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_cursor SET lease_owner = 'thief' WHERE folder_key = 'inbox'");

            return MailboxGraphFake::json(['error' => ['code' => 'syncStateNotFound']], 410);
        };
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertSame([], $this->events->of(MailboxResyncedEvent::class));
    }

    public function testFolderAndDirectoryGuardsOfTheMessages(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        $this->graph->messages['m1'] = MailboxGraphFake::message('m1');
        $this->engine->fetchMessage($this->ana, 'archive', new ProviderMessageId('m1'), MessageOrigin::Sync);
        $this->engine->sweepFolder($this->ana, 'archive');
        self::assertSame([], $this->ports->stored);

        // A folder the host stopped following loses its cursor.
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox']));
        $this->engine->sweepFolder($this->ana, 'sentitems');
        self::assertSame(['inbox'], array_map(static fn (array $c): string => $c['folder_key'], $this->mailboxStore->cursors($this->ana)));

        $this->engine->fetchMessage($this->ana, 'inbox', new ProviderMessageId('gone'), MessageOrigin::Sync);
        self::assertTrue($this->log->has('Mailbox message gone before it was read.'));
        $this->ports->policy = static fn (MessageEnvelope $e): ExclusionDecision => $e->complete && $e->listId === 'news.example.org' ? ExclusionDecision::exclude('lists') : ExclusionDecision::keep();
        $this->engine->fetchMessage($this->ana, 'inbox', new ProviderMessageId('m1'), MessageOrigin::Sync);
        self::assertSame([], $this->ports->stored);
        self::assertCount(0, $this->graph->matching('/attachments'), 'excluded before the attachment list');

        // A gateway the configuration does not enable drops the work.
        $this->ports->add(new MailboxSettings($this->ana, MailboxProvider::Gmail, 'ana@example.com', []));
        $this->engine->sweepFolder($this->ana, 'inbox');

        // The directory forgot the mailbox: the next message deletes its rows.
        unset($this->ports->mailboxes['mbx-ana']);
        $this->engine->fetchMessage($this->ana, 'inbox', new ProviderMessageId('m1'), MessageOrigin::Sync);
        self::assertSame(MailboxStatus::Unknown, $this->engine->status($this->ana)->status);
    }

    public function testAPermanentAttachmentErrorIsStoredUnavailableAndReportedOnce(): void
    {
        // The attachment is gone (404): the message is delivered and the attachment is never read again.
        $this->engine->start($this->ana);
        $this->drain();
        $this->graph->messages['m1']    = MailboxGraphFake::message('m1', ['hasAttachments' => true]);
        $this->graph->attachments['m1'] = [['@odata.type' => '#microsoft.graph.fileAttachment', 'id' => 'att-1', 'name' => 'x.png', 'isInline' => true]];
        $this->graph->override          = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/attachments/att-1?') ? MailboxGraphFake::json(['error' => ['code' => 'ErrorItemNotFound']], 404) : null;
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        self::assertSame([], $this->drain(), 'acknowledged: nothing is retried');

        $stored = $this->ports->stored["mbx-ana\nm1"] ?? null;
        self::assertNotNull($stored);
        self::assertSame(AttachmentUnavailableReason::NotFound, $stored->attachments[0]->unavailable);
        self::assertTrue($stored->attachments[0]->isUnavailable());
        $events = $this->events->of(MailboxAttachmentUnavailableEvent::class);
        self::assertCount(1, $events);
        self::assertSame(['mbx-ana', 'inbox', 'm1', 'att-1', AttachmentUnavailableReason::NotFound], [$events[0]->mailbox->value, $events[0]->folder->key, $events[0]->message->value, $events[0]->attachment->value, $events[0]->reason]);
        self::assertSame(MailboxAttachmentUnavailableEvent::fingerprintOf($this->ana, new ProviderMessageId('m1'), new ProviderAttachmentId('att-1')), $events[0]->fingerprint);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\z/', $events[0]->fingerprint);
        self::assertNotSame($events[0]->fingerprint, MailboxAttachmentUnavailableEvent::fingerprintOf($this->ana, new ProviderMessageId('m1'), new ProviderAttachmentId('att-2')));
        $warnings = array_values(array_filter($this->log->records, static fn (array $r): bool => str_contains($r['message'], 'attachment unavailable at the provider')));
        self::assertCount(1, $warnings);
        self::assertSame(['bundle' => 'NowoMailKitBundle', 'mailbox' => 'mbx-ana', 'reason' => 'not_found', 'fingerprint' => $events[0]->fingerprint], $warnings[0]['context']);

        // A redelivery is a duplicate for the sink: no second report.
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        $this->drain();
        self::assertCount(1, $this->events->of(MailboxAttachmentUnavailableEvent::class));
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function refusedLookups(): iterable
    {
        yield 'bad request' => [400, 'BadRequest'];
        yield 'one attachment forbidden, not the mailbox' => [403, 'ErrorItemAccessRefused'];
        yield 'method not allowed' => [405, 'ErrorInvalidRequest'];
    }

    #[DataProvider('refusedLookups')]
    public function testARefusedContentIdLookupNeverKeepsTheMessageFromTheSink(int $status, string $code): void
    {
        $this->messageWithInlineImages();
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/attachments/att-') ? MailboxGraphFake::json(['error' => ['code' => $code, 'message' => 'secret payload']], $status) : null;
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        self::assertSame([], $this->drain(), 'acknowledged: nothing is retried or lost');

        self::assertSame(["mbx-ana\nm1"], array_keys($this->ports->stored));
        self::assertSame([], $this->ports->duplicates, 'stored once');
        $attachments = $this->ports->stored["mbx-ana\nm1"]->attachments;
        self::assertSame([[null, true, true], [null, true, true]], array_map(static fn (AttachmentRef $a): array => [$a->contentId, $a->inline, $a->isDownloadable()], $attachments));
        self::assertSame([], $this->events->of(MailboxAttachmentUnavailableEvent::class));
        self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status);
        self::assertCount(2, $this->graph->matching('/attachments/att-'), 'one lookup per image, no second form');
        self::assertSame([['level' => 'warning', 'message' => 'Microsoft Graph refused the Content-ID lookup of an inline attachment; the message is delivered without it.', 'context' => ['bundle' => 'NowoMailKitBundle', 'mailbox' => 'mbx-ana', 'operation' => 'get_attachment', 'status' => $status, 'code' => $code]]], $this->lookupWarnings());
    }

    public function testAnOversizedContentIdAnswerNeverKeepsTheMessageFromTheSink(): void
    {
        $this->messageWithInlineImages();
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/attachments/att-1?') ? MailboxGraphFake::json(['contentId' => str_repeat('x', 300_000)]) : null;
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        self::assertSame([], $this->drain());
        self::assertSame([null, 'two@x.example'], array_map(static fn (AttachmentRef $a): ?string => $a->contentId, $this->ports->stored["mbx-ana\nm1"]->attachments));
        self::assertCount(1, $this->lookupWarnings());
    }

    public function testTheContentIdIsReadThroughTheFileAttachmentCast(): void
    {
        $this->messageWithInlineImages();
        // The qualified property name is read too.
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/attachments/att-1?') ? MailboxGraphFake::json(['id' => 'att-1', 'microsoft.graph.fileAttachment/contentId' => '<one@x.example>']) : null;
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        self::assertSame([], $this->drain());
        self::assertSame(['one@x.example', 'two@x.example'], array_map(static fn (AttachmentRef $a): ?string => $a->contentId, $this->ports->stored["mbx-ana\nm1"]->attachments));
        self::assertCount(2, $this->graph->matching('?$select=id,isInline,microsoft.graph.fileAttachment/contentId'));
        self::assertSame([], $this->lookupWarnings());

        $this->graph->messages['m2']    = MailboxGraphFake::message('m2', ['hasAttachments' => true]);
        $this->graph->attachments['m2'] = $this->graph->attachments['m1'];
        $this->graph->override          = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/attachments/att-') ? new MockResponse('not json') : null;
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm2'));
        self::assertSame([], $this->drain());
        self::assertNull($this->ports->stored["mbx-ana\nm2"]->attachments[0]->contentId);
    }

    public function testATransientContentIdLookupFailureIsRetried(): void
    {
        $this->messageWithInlineImages();
        foreach ([408, 425, 429, 503, 500, 0] as $status) {
            $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/attachments/att-') ? ($status === 0 ? new MockResponse('', ['error' => 'connection reset']) : MailboxGraphFake::json(['error' => ['code' => 'x']], $status)) : null;
            $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
            $failures = $this->drain();
            self::assertCount(1, $failures);
            self::assertNotInstanceOf(UnrecoverableMessageHandlingException::class, $failures[0], 'Messenger retries it');
            self::assertSame([], $this->ports->stored);
        }
        self::assertSame([], $this->lookupWarnings());

        $this->graph->override = null;
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        self::assertSame([], $this->drain());
        self::assertCount(1, $this->ports->stored);
    }

    public function testAMessageWithOnlyInlineImagesIsStoredOnceWithThem(): void
    {
        $this->messageWithInlineImages();
        $this->graph->messages['m1']    = MailboxGraphFake::message('m1', ['hasAttachments' => false, 'body' => ['contentType' => 'html', 'content' => '<img src="cid:one@x.example"><img src="cid:two@x.example">']]);
        $this->graph->messages['plain'] = MailboxGraphFake::message('plain');
        foreach (['m1', 'm1', 'plain'] as $id) {
            $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', $id));
        }
        self::assertSame([], $this->drain());

        self::assertSame(["mbx-ana\nm1", "mbx-ana\nplain"], array_keys($this->ports->stored));
        self::assertSame(["mbx-ana\nm1"], $this->ports->duplicates, 'the second sync of the same message adds nothing');
        self::assertSame(['one@x.example', 'two@x.example'], array_map(static fn (AttachmentRef $a): ?string => $a->contentId, $this->ports->stored["mbx-ana\nm1"]->attachments));
        self::assertCount(1, $this->graph->matching('/me/messages/plain'), 'no attachment request without cid: images');
    }

    public function testATransientAnswerNeverMarksAFolderRefused(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        foreach ([408, 425, 429, 502] as $status) {
            $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/delta') ? MailboxGraphFake::json(['error' => ['code' => 'x']], $status) : null;

            try {
                $this->engine->sweepFolder($this->ana, 'inbox');
                self::fail('Expected a provider failure.');
            } catch (MailboxProviderFailure $failure) {
                self::assertTrue($failure->isRetryable());
            }
            self::assertNull($this->engine->status($this->ana)->folders[0]->syncError);
        }
    }

    /**
     * @return iterable<string, array{int, string, GrantFailureReason}>
     */
    public static function grantFailuresOfALookup(): iterable
    {
        yield 'token refused' => [401, 'InvalidAuthenticationToken', GrantFailureReason::Revoked];
        yield 'consent withdrawn' => [403, 'ErrorAccessDenied', GrantFailureReason::ConsentMissing];
        yield 'scope missing' => [403, 'ErrorInsufficientPermissionsInAccessToken', GrantFailureReason::ScopeMissing];
    }

    #[DataProvider('grantFailuresOfALookup')]
    public function testAGrantFailureOfTheContentIdLookupPausesTheMailbox(int $status, string $code, GrantFailureReason $reason): void
    {
        $this->messageWithInlineImages();
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/attachments/att-') ? MailboxGraphFake::json(['error' => ['code' => $code]], $status) : null;
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        $this->drain();

        self::assertSame([MailboxStatus::PausedGrant, $reason], [$this->engine->status($this->ana)->status, $this->engine->status($this->ana)->reason]);
        self::assertCount(1, $this->events->of(MailboxGrantFailedEvent::class));
        self::assertSame([], $this->ports->stored);
        self::assertSame([], $this->lookupWarnings());
    }

    /**
     * A started mailbox and a message `m1` with two inline images.
     */
    private function messageWithInlineImages(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        $this->graph->messages['m1']    = MailboxGraphFake::message('m1', ['hasAttachments' => true]);
        $this->graph->attachments['m1'] = [
            ['@odata.type' => '#microsoft.graph.fileAttachment', 'id' => 'att-1', 'name' => 'x.png', 'isInline' => true, 'contentId' => '<one@x.example>'],
            ['@odata.type' => '#microsoft.graph.fileAttachment', 'id' => 'att-2', 'name' => 'y.png', 'isInline' => true, 'contentId' => '<two@x.example>'],
        ];
    }

    /**
     * @return list<array{level: mixed, message: string, context: array<mixed>}>
     */
    private function lookupWarnings(): array
    {
        return array_values(array_filter($this->log->records, static fn (array $r): bool => str_contains($r['message'], 'Content-ID lookup')));
    }

    public function testGrantFailuresDuringFetchAndRenewPause(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        $this->graph->messages['m1'] = MailboxGraphFake::message('m1');
        $this->graph->override       = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/me/messages/') ? MailboxGraphFake::json(['error' => ['code' => 'ErrorAccessDenied']], 403) : null;
        $this->bus->dispatch(new FetchMailboxMessage('mbx-ana', 'inbox', 'm1'));
        self::assertSame([], $this->drain());
        self::assertSame(GrantFailureReason::ConsentMissing, $this->engine->status($this->ana)->reason);

        // The consent is back: the fetch kept during the pause runs again after the resume.
        $this->graph->override = null;
        $this->engine->resume($this->ana);
        $this->drain();
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $path === '/v1.0/me?$select=id,mail,userPrincipalName' ? MailboxGraphFake::json(['error' => ['code' => 'MailboxNotEnabledForRESTAPI']], 404) : null;
        $this->bus->dispatch(new RenewMailboxSubscriptions('mbx-ana'));
        self::assertSame([], $this->drain());
        self::assertSame(GrantFailureReason::MailboxNotFound, $this->engine->status($this->ana)->reason);
        self::assertCount(2, $this->events->of(MailboxGrantFailedEvent::class));
        self::assertArrayHasKey("mbx-ana\nm1", $this->ports->stored, 'the fetch kept during the pause ran after the resume');
        self::assertSame(0, (int) $this->mailboxConnection->fetchOne('SELECT COUNT(*) FROM mail_kit_mailbox_held'));
    }

    public function testRenewalsAndLifecycleEvents(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        $subscriptions = $this->mailboxStore->subscriptions($this->ana);
        self::assertCount(2, $subscriptions);

        // Nothing expires soon: nothing to do (the account is checked again).
        $this->engine->renew($this->ana);
        self::assertSame([], $this->graph->renewed);
        self::assertCount(4, $this->graph->matching('/v1.0/me?'), 'start, two first sweeps and the renewal');

        // reauthorizationRequired renews at once, only for the subscription it names.
        $this->engine->renew($this->ana, RenewMailboxSubscriptions::REAUTHORIZE, $subscriptions[0]['id']);
        self::assertSame([$subscriptions[0]['id']], $this->graph->renewed);

        // subscriptionRemoved recreates.
        $this->engine->renew($this->ana, RenewMailboxSubscriptions::REMOVED, $subscriptions[1]['id']);
        self::assertCount(3, $this->graph->subscribed);

        // Close to expiry: renewed; gone at Graph: recreated.
        $this->clock->sleep(7 * 86_400 - 3600);
        $current                                           = $this->mailboxStore->subscriptions($this->ana);
        $this->graph->goneSubscriptions[$current[0]['id']] = true;
        $this->engine->renew($this->ana);
        self::assertCount(4, $this->graph->subscribed);
        self::assertContains($current[1]['id'], $this->graph->renewed);

        // A folder no longer followed loses its subscription (remote and local) and its cursor.
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['inbox']));
        $this->engine->renew($this->ana);
        self::assertCount(1, $this->mailboxStore->subscriptions($this->ana));
        self::assertCount(1, $this->graph->unsubscribed);
        self::assertSame(['inbox'], array_map(static fn (array $c): string => $c['folder_key'], $this->mailboxStore->cursors($this->ana)));
        // A remote delete that fails is best effort.
        $this->ports->add(MemoryMailboxPorts::settings('mbx-ana', 'ana@example.com', ['archive']));
        $this->graph->override = static fn (string $method): ?MockResponse => $method === 'DELETE' ? MailboxGraphFake::json(['error' => ['code' => 'x']], 500) : null;
        $this->engine->renew($this->ana);
        self::assertSame(['archive'], array_map(static fn (array $s): string => $s['folder_key'], $this->mailboxStore->subscriptions($this->ana)));
    }

    public function testARefusedSubscriptionLeavesTheFolderSweepOnly(): void
    {
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && $path === '/v1.0/subscriptions' ? MailboxGraphFake::json(['error' => ['code' => 'ExtensionError']], 400) : null;
        self::assertSame(MailboxStatus::Active, $this->engine->start($this->ana)->status);
        self::assertSame([], $this->mailboxStore->subscriptions($this->ana));
        self::assertTrue($this->log->has('the folder is synced by the sweep only'));

        $this->graph->override = static fn (string $method, string $path): ?MockResponse => $method === 'POST' && $path === '/v1.0/subscriptions' ? MailboxGraphFake::json(['error' => ['code' => 'x']], 503, ['retry-after' => '7']) : null;
        $this->expectException(MailboxProviderFailure::class);
        $this->engine->renew($this->ana);
    }

    public function testRenewAllContinuesAfterAFailure(): void
    {
        $this->ports->add(MemoryMailboxPorts::settings('mbx-bob', 'ana@example.com'));
        $this->engine->start($this->ana);
        $this->engine->start(new MailboxId('mbx-bob'));
        $this->graph->override = static fn (string $method, string $path, array $body): ?MockResponse => null;
        self::assertSame(0, $this->engine->renewAll());
        $this->ports->tokenOverride = static fn (MailboxId $id): never => throw new MailboxTokenUnavailable();
        self::assertSame(2, $this->engine->renewAll());
        self::assertTrue($this->log->has('Mailbox subscriptions not renewed.'));
        $this->bus->messages = [];
        $this->handler->renew(new RenewMailboxSubscriptions());
    }

    public function testDisconnectDeletesRemoteSubscriptionsAndRows(): void
    {
        $this->engine->start($this->ana);
        $result = $this->engine->disconnect($this->ana);
        self::assertSame([2, false], [$result->subscriptionsDeleted, $result->remoteCleanupFailed]);
        self::assertSame(5, $result->rowsDeleted);
        self::assertSame(MailboxStatus::Unknown, $this->engine->status($this->ana)->status);

        // A remote failure is reported; the rows go anyway.
        $this->engine->start($this->ana);
        $this->graph->override = static fn (string $method): ?MockResponse => $method === 'DELETE' ? MailboxGraphFake::json(['error' => ['code' => 'x']], 500) : null;
        $result                = $this->engine->disconnect($this->ana);
        self::assertSame([0, true, 5], [$result->subscriptionsDeleted, $result->remoteCleanupFailed, $result->rowsDeleted]);

        // A dead grant stops after the first attempt.
        $this->graph->override = null;
        $this->engine->start($this->ana);
        $this->ports->revoked['mbx-ana'] = GrantFailureReason::Revoked;
        $result                          = $this->engine->disconnect($this->ana);
        self::assertTrue($result->remoteCleanupFailed);
        self::assertSame(1, count($this->log->records) > 0 ? 1 : 0);

        // A provider that is not enabled cannot clean up remotely.
        unset($this->ports->revoked['mbx-ana']);
        $this->engine->start($this->ana);
        $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox SET provider = 'gmail'");
        self::assertTrue($this->engine->disconnect($this->ana)->remoteCleanupFailed);
        self::assertSame(0, $this->engine->disconnect($this->ana)->rowsDeleted);
    }

    public function testEverySweepChecksTheAccountBehindTheToken(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        $before = count($this->graph->matching('/delta'));
        // The host now hands this mailbox a token of another account.
        $this->graph->account             = ['id' => 'pedro-id', 'mail' => 'ana@example.com'];
        $this->graph->delta['inbox']      = [[['id' => 'foreign']]];
        $this->graph->messages['foreign'] = MailboxGraphFake::message('foreign');
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertSame(GrantFailureReason::AccountMismatch, $this->engine->status($this->ana)->reason);
        self::assertCount($before, $this->graph->matching('/delta'), 'the folder is not paged with the foreign token');
        self::assertSame([], $this->drain());
        self::assertSame([], $this->ports->stored);
    }

    public function testAMoveBetweenFollowedFoldersIsNotADeletion(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        // m5 moved from Inbox to Sent Items (same immutable id); m6 was deleted.
        $this->graph->messages['m5']     = MailboxGraphFake::message('m5');
        $this->graph->after['inbox']     = [['id' => 'm5', '@removed' => ['reason' => 'changed']], ['id' => 'm6', '@removed' => ['reason' => 'deleted']]];
        $this->graph->after['sentitems'] = [['id' => 'm5']];
        $this->engine->sweep($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame(['mbx-ana' . "\n" . 'm5' . "\n" . 'inbox' . "\n" . 'moved_out', 'mbx-ana' . "\n" . 'm6' . "\n" . 'inbox' . "\n" . 'deleted'], $this->ports->removedMessages);
        self::assertSame('sentitems', $this->ports->stored['mbx-ana' . "\n" . 'm5']->folder->key);
    }

    public function testADeletedSentMessageForgetsItsWriterAndAMoveKeepsIt(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        foreach (['m5', 'm6'] as $id) {
            $this->mailboxConnection->insert('mail_kit_mailbox_send_writer', ['mailbox_id' => 'mbx-ana', 'idempotency_key' => 'key-of-' . $id . '-0000001', 'writer_id' => 'u-1', 'writer_name' => 'Ana', 'recorded_at' => 1, 'provider_message_id' => $id]);
        }
        $this->graph->messages['m5'] = MailboxGraphFake::message('m5');
        $this->graph->after['inbox'] = [['id' => 'm5', '@removed' => ['reason' => 'changed']], ['id' => 'm6', '@removed' => ['reason' => 'deleted']]];
        $this->engine->sweep($this->ana);
        $this->drain();
        self::assertSame(['m5'], $this->mailboxConnection->fetchFirstColumn('SELECT provider_message_id FROM mail_kit_mailbox_send_writer'));
    }

    public function testARefusedFolderIsRecordedOnceAndClearedByTheNextGoodSweep(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/delta') ? MailboxGraphFake::json(['error' => ['code' => 'BadRequest']], 400) : null;
        $this->bus->dispatch(new SyncMailboxFolder('mbx-ana', 'inbox'));
        $this->bus->dispatch(new SyncMailboxFolder('mbx-ana', 'inbox'));
        self::assertSame([], $this->drain(), 'the sweep is acknowledged, not unrecoverable');
        self::assertCount(1, $this->events->of(MailboxFolderSyncFailedEvent::class));
        self::assertSame(['refused', 'BadRequest'], [$this->events->of(MailboxFolderSyncFailedEvent::class)[0]->reason, $this->events->of(MailboxFolderSyncFailedEvent::class)[0]->providerCode]);
        $inbox = $this->engine->status($this->ana)->folders[0];
        self::assertSame(['inbox', 'refused:BadRequest'], [$inbox->folder->key, $inbox->syncError]);
        // The log line names the operation, the status and the Graph code only (request 2026-11-29).
        $warning = $this->refusalLog();
        self::assertSame(['bundle' => 'NowoMailKitBundle', 'mailbox' => 'mbx-ana', 'reason' => 'refused', 'operation' => 'delta', 'status' => 400, 'graph_code' => 'BadRequest'], $warning);
        self::assertNotNull($inbox->syncErrorSince);
        self::assertSame(MailboxStatus::Active, $this->engine->status($this->ana)->status);

        $this->graph->override = null;
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertNull($this->engine->status($this->ana)->folders[0]->syncError);
        // A transient failure is not a folder error.
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/delta') ? MailboxGraphFake::json(['error' => ['code' => 'x']], 503) : null;
        $this->expectException(MailboxProviderFailure::class);
        $this->engine->sweepFolder($this->ana, 'inbox');
    }

    public function testARefusedFirstDeltaKeepsTheGraphCodeOnTheFolder(): void
    {
        // Both tries of the first delta are refused (with and without the date filter): one ordinary refusal, no loop.
        $this->graph->override = static fn (string $method, string $path): ?MockResponse => str_contains($path, '/delta') ? MailboxGraphFake::json(['error' => ['code' => 'ErrorInvalidUrlQueryFilterWithAVeryLongName']], 400) : null;
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        $inbox = $this->engine->status($this->ana)->folders[0];
        self::assertSame('refused:ErrorInvalidUrlQueryFilterWithAVeryLongName', $inbox->syncError);
        self::assertSame('ErrorInvalidUrlQueryFilterWithAVeryLongName', $this->events->of(MailboxFolderSyncFailedEvent::class)[0]->providerCode);
        self::assertSame('ErrorInvalidUrlQueryFilterWithAVeryLongName', $this->refusalLog()['graph_code'] ?? null);
        self::assertCount(4, $this->graph->matching('/delta'), 'two folders, two tries each');
        self::assertNull($this->mailboxStore->cursor($this->ana, 'inbox')['cursor'] ?? null);
    }

    public function testARefusedDateFilterFallsBackOnceAndKeepsTheWindow(): void
    {
        // Clock 2026-11-23 12:00 UTC, window P7D: messages received before 2026-11-16 12:00 UTC are not imported.
        $this->graph->delta['inbox'] = [[
            ['id' => 'old', 'receivedDateTime' => '2026-11-01T08:00:00Z'],
            ['id' => 'new', 'receivedDateTime' => '2026-11-20T08:00:00Z'],
        ]];
        $this->graph->messages['new'] = MailboxGraphFake::message('new');
        $this->graph->override        = static fn (string $method, string $path): ?MockResponse => str_contains($path, '$filter=') ? MailboxGraphFake::json(['error' => ['code' => 'ErrorInvalidRequest']], 400) : null;
        $this->engine->start($this->ana);
        self::assertSame([], $this->drain());
        self::assertSame(['mbx-ana' . "\n" . 'new'], array_keys($this->ports->stored));
        self::assertNull($this->engine->status($this->ana)->folders[0]->syncError);
        self::assertStringEndsWith('#mail-kit-since=1794830400', $this->mailboxStore->cursor($this->ana, 'inbox')['cursor'] ?? '');

        // The delta link keeps the window: an old message moved in later is not imported, a new one is.
        $this->graph->after['inbox']    = [['id' => 'moved-old', 'receivedDateTime' => '2026-10-01T08:00:00Z'], ['id' => 'later', 'receivedDateTime' => '2026-11-23T09:00:00Z']];
        $this->graph->messages['later'] = MailboxGraphFake::message('later');
        $this->engine->sweep($this->ana, FolderRef::inbox());
        self::assertSame([], $this->drain());
        self::assertSame(['mbx-ana' . "\n" . 'new', 'mbx-ana' . "\n" . 'later'], array_keys($this->ports->stored));
    }

    public function testALeaseLostDuringRemovalChecksStopsTheRun(): void
    {
        $this->engine->start($this->ana);
        $this->drain();
        $this->graph->after['inbox'] = [['id' => 'm7', '@removed' => ['reason' => 'deleted']]];
        $this->graph->override       = function (string $method, string $path): ?MockResponse {
            if (str_contains($path, 'parentFolderId')) {
                $this->mailboxConnection->executeStatement("UPDATE mail_kit_mailbox_cursor SET lease_owner = 'thief' WHERE folder_key = 'inbox'");
            }

            return null;
        };
        $this->engine->sweepFolder($this->ana, 'inbox');
        self::assertSame([], $this->ports->removedMessages);
    }

    public function testCallsAreMetered(): void
    {
        $this->engine->start($this->ana);
        $operations = array_map(static fn (ProviderCall $c): string => $c->operation, $this->ports->calls);
        self::assertSame(['account', 'subscribe', 'subscribe'], $operations);
        foreach ($this->ports->calls as $call) {
            self::assertSame('mbx-ana', $call->mailbox->value);
        }
        self::assertContains('stored', array_map(static fn (StoreOutcome $outcome): string => $outcome->value, StoreOutcome::cases()));
    }

    /**
     * Context of the folder refusal warning.
     *
     * @return array<mixed>
     */
    private function refusalLog(): array
    {
        foreach ($this->log->records as $record) {
            if (str_contains($record['message'], 'sweep refused by the provider')) {
                return $record['context'];
            }
        }

        return [];
    }
}
