<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use Nowo\MailKitBundle\Concurrency\DispatchFailures;
use Nowo\MailKitBundle\Concurrency\StorageConflicts;
use Nowo\MailKitBundle\Mailbox\Event\MailboxAttachmentUnavailableEvent;
use Nowo\MailKitBundle\Mailbox\Event\MailboxFolderSyncFailedEvent;
use Nowo\MailKitBundle\Mailbox\Event\MailboxGrantFailedEvent;
use Nowo\MailKitBundle\Mailbox\Event\MailboxResyncedEvent;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxTokenUnavailable;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\DeliverSentCopy;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\FetchMailboxMessage;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\ReconcileMailboxSend;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\RenewMailboxSubscriptions;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\SyncMailboxFolder;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Port\MailboxCallObserverInterface;
use Nowo\MailKitBundle\Mailbox\Port\MailboxDirectoryInterface;
use Nowo\MailKitBundle\Mailbox\Port\MailboxExclusionPolicyInterface;
use Nowo\MailKitBundle\Mailbox\Port\MailboxMessageIndexInterface;
use Nowo\MailKitBundle\Mailbox\Port\MailboxMessageSinkInterface;
use Nowo\MailKitBundle\Mailbox\Port\MailboxTokenProviderInterface;
use Nowo\MailKitBundle\Mailbox\Service\MailboxSyncInterface;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentRef;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentUnavailableReason;
use Nowo\MailKitBundle\Mailbox\Value\DisconnectResult;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\FolderSyncState;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSyncStatus;
use Nowo\MailKitBundle\Mailbox\Value\MessageEnvelope;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Mailbox\Value\RemovalReason;
use Nowo\MailKitBundle\Mailbox\Value\StoreOutcome;
use Nowo\MailKitBundle\Tracking\EmailTracker;
use Nowo\TransactionContract\TransientStorageFailure;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

use function bin2hex;
use function count;
use function gmdate;
use function in_array;
use function max;
use function min;
use function preg_match;
use function random_bytes;
use function strtr;
use function substr;

use const DATE_ATOM;

/**
 * The delegated-mailbox engine (2.5.0, design sections 6 and 9): the default {@see MailboxSyncInterface} and the work
 * behind the Messenger messages. Stateless: every operation reads the directory and MailKit's rows again and builds
 * its own {@see MailboxSession} (FrankenPHP worker mode, kernel reset off).
 *
 * - **One sweeper per folder**: a lease taken by one conditional update; a sweep that finds the lease held sets
 *   `rerun` and ends; the holder enqueues one more sweep when it finishes with `rerun` set.
 * - **Cursor compare-and-set** on its version and the lease owner after every page (the page's fetches are enqueued
 *   first: at least once; the sink deduplicates). A lost lease stops the run without writing.
 * - **Lost cursor** (Graph 410): cleared in the holder's CAS, {@see MailboxResyncedEvent}, restart from the resync
 *   window, or from the last complete sweep when that is longer ago (2.19.0).
 * - **Grant failure**: one conditional transition to `PausedGrant`; only its winner dispatches
 *   {@see MailboxGrantFailedEvent}; the failure is rethrown (the Messenger handler makes it unrecoverable). Transient
 *   errors never pause.
 * - **Exclusion** before the fetch when the change page gives the sender, and always after the fetch, before the
 *   attachments list and the normalisation (an excluded body is dropped in memory).
 * - **Known messages** (owner answer Q1, 2026-11-24): with the optional {@see MailboxMessageIndexInterface}, each page
 *   asks the host once which of its messages it already stores in that folder and enqueues no fetch for them.
 * - **Sent copy** (send path, Q-MB-6): {@see deliverSentCopy()} fetches a sent message from Sent Items whether or not
 *   that folder is followed and stores it with `MessageOrigin::SentCopy`, without the exclusion policy (the mailbox's
 *   own send). 2.11.0: the writer recorded with the send travels on it; with the mailbox tracking policy (an
 *   {@see EmailTracker} given), every message delivered to the sink, whatever its folder or origin, loses this
 *   application's pixel and gets its tracked links back as the original ones (audit ZFX-M2 / V-M1), and a message the
 *   sweep finds deleted (not moved) forgets its writer.
 * - **Send-only providers** (phase B2, Gmail, {@see SendOnlyMailboxGatewayInterface}): start / resume only check the
 *   account (and bind it); no cursor, subscription, sweep, renewal or sent copy ever runs for such a mailbox.
 * - **Acknowledging providers** (2.12.0, IMAP, {@see AcknowledgingMailboxGatewayInterface}): after the sink answered
 *   for a synced message, the gateway is told (IMAP flags it `\Seen` and moves it to the processed folder); an excluded
 *   message is never acknowledged. Providers without change notifications get no subscription: swept only.
 * - **Missing folder** (2.13.0): recorded as `folder_missing` with one event; the folder then gets no provider call and
 *   no subscription, its messages are not reported as removed, and the cursor is kept. start(), resume() and a sweep()
 *   that names the folder ask once more; a good answer goes on from the kept cursor.
 * - **Pause** (2.19.0): a queued fetch or sent copy that meets a pause of either kind, and the one that finds the grant
 *   failure, are kept as ids ({@see MailboxStore::hold()}); after the resume the sweep, once it has checked the account,
 *   queues them again with their origin. For an unknown or disconnected mailbox they are dropped.
 */
final class MailboxSyncEngine implements MailboxSyncInterface
{
    /** Seconds before the last complete sweep a resync starts at (clock differences, mail that was still arriving). */
    private const RESYNC_OVERLAP = 3600;

    /**
     * @param array<string, MailboxGatewayInterface> $gateways enabled providers by {@see MailboxProvider} value
     * @param EmailTracker|null $tracker 2.11.0: with `mailboxes.tracking_policy`, removes MailKit's tracking from sent copies
     */
    public function __construct(
        private readonly MailboxStore $store,
        private readonly MailboxDirectoryInterface $directory,
        private readonly MailboxTokenProviderInterface $tokens,
        private readonly MailboxMessageSinkInterface $sink,
        private readonly MailboxExclusionPolicyInterface $exclusion,
        private readonly MailboxCallObserverInterface $observer,
        private readonly array $gateways,
        private readonly MessageBusInterface $bus,
        private readonly MailboxSyncOptions $options = new MailboxSyncOptions(),
        private readonly ?EventDispatcherInterface $events = null,
        private readonly ?ClockInterface $clock = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?MailboxMessageIndexInterface $index = null,
        private readonly ?EmailTracker $tracker = null,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function start(MailboxId $mailbox): MailboxSyncStatus
    {
        $settings = $this->directory->mailbox($mailbox);
        if (!$settings instanceof MailboxSettings) {
            $this->disconnect($mailbox);

            return $this->status($mailbox);
        }
        $gateway = $this->gateway($settings->provider);
        $this->assertSettings($settings);
        $this->store->insertMailbox($mailbox, $settings->provider);
        if ($settings->paused) {
            $this->store->pauseByHost($mailbox);
        }
        if (($this->store->mailbox($mailbox)['status'] ?? null) === MailboxStatus::Active) {
            $this->activate($settings, $gateway);
        }

        return $this->status($mailbox);
    }

    /**
     * {@inheritDoc}
     */
    public function pause(MailboxId $mailbox): MailboxSyncStatus
    {
        if ($this->store->pauseByHost($mailbox)) {
            $this->logger?->info('Mailbox paused by the host.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);
        }

        return $this->status($mailbox);
    }

    /**
     * {@inheritDoc}
     */
    public function resume(MailboxId $mailbox): MailboxSyncStatus
    {
        $row = $this->store->mailbox($mailbox);
        if ($row === null) {
            return $this->start($mailbox);
        }
        $settings = $this->directory->mailbox($mailbox);
        if (!$settings instanceof MailboxSettings) {
            $this->disconnect($mailbox);

            return $this->status($mailbox);
        }
        $gateway = $this->gateway($settings->provider);
        $this->assertSettings($settings);
        if ($settings->paused) {
            $this->store->pauseByHost($mailbox);

            return $this->status($mailbox);
        }
        if ($this->store->activate($mailbox) || $row['status'] === MailboxStatus::Active) {
            $this->activate($settings, $gateway);
        }

        return $this->status($mailbox);
    }

    /**
     * {@inheritDoc}
     */
    public function sweep(MailboxId $mailbox, ?FolderRef $folder = null): void
    {
        if (($this->store->mailbox($mailbox)['status'] ?? null) !== MailboxStatus::Active) {
            return;
        }
        $settings = $this->directory->mailbox($mailbox);
        foreach ($settings instanceof MailboxSettings ? $settings->folders : [] as $followed) {
            if (!$folder instanceof FolderRef || $folder->equals($followed)) {
                if ($folder instanceof FolderRef) {
                    // 2.13.0: naming the folder asks again about one known to be missing; a sweep of all does not.
                    $this->store->requestMissingFolderCheck($mailbox, $followed->key);
                }
                $this->bus->dispatch(new SyncMailboxFolder($mailbox->value, $followed->key));
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function status(MailboxId $mailbox): MailboxSyncStatus
    {
        $row = $this->store->mailbox($mailbox);
        if ($row === null) {
            return new MailboxSyncStatus($mailbox, MailboxStatus::Unknown);
        }
        $states = [];
        foreach ($this->store->cursors($mailbox) as $cursor) {
            $states[$cursor['folder_key']] = ['complete' => $cursor['last_complete_at'], 'expires' => null, 'error' => $cursor['sync_error'], 'error_at' => $cursor['sync_error_at']];
        }
        foreach ($this->store->subscriptions($mailbox) as $subscription) {
            $states[$subscription['folder_key']] = ['expires' => $subscription['expires_at']] + ($states[$subscription['folder_key']] ?? ['complete' => null, 'error' => null, 'error_at' => null]);
        }
        $folders = [];
        foreach ($states as $key => $state) {
            $folders[] = new FolderSyncState(new FolderRef((string) $key), $this->time($state['complete']), $this->time($state['expires']), $state['error'], $this->time($state['error_at']));
        }

        return new MailboxSyncStatus($mailbox, $row['status'], $row['status'] === MailboxStatus::PausedGrant ? $row['reason'] : null, $folders, MailboxProvider::tryFrom($row['provider']));
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(MailboxId $mailbox): DisconnectResult
    {
        $row           = $this->store->mailbox($mailbox);
        $subscriptions = $this->store->subscriptions($mailbox);
        $deleted       = 0;
        $failed        = false;
        $provider      = MailboxProvider::tryFrom($row['provider'] ?? '');
        $gateway       = $provider !== null ? ($this->gateways[$provider->value] ?? null) : null;
        if ($subscriptions !== []) {
            if ($gateway === null) {
                $failed = true;
            } else {
                $session = new MailboxSession($mailbox, $gateway->provider(), null, $row['account_hash'] ?? null, $this->tokens, $this->observer, $this->logger, true);
                foreach ($subscriptions as $subscription) {
                    try {
                        $gateway->unsubscribe($session, $subscription['id']);
                        ++$deleted;
                    } catch (Throwable $failure) {
                        if (StorageConflicts::isConflict($failure)) {
                            // 2.19.0: the host's token provider or observer met it, perhaps on this connection: MySQL then
                            // ends the whole transaction, and deleting now would commit half of the caller's work.
                            throw $failure instanceof TransientStorageFailure ? $failure : TransientStorageFailure::fromPrevious($failure);
                        }
                        // Best effort: the subscription expires at the provider; its notifications are refused as unknown.
                        $failed = true;
                        $this->logger?->notice('Mailbox subscription not deleted remotely; it expires by itself.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
                        if (!$failure instanceof MailboxProviderFailure) {
                            break;
                        }
                    }
                }
            }
        }
        $rows = $this->store->deleteMailbox($mailbox);
        $this->logger?->info('Mailbox disconnected.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'rows' => $rows, 'remote_cleanup_failed' => $failed]);

        return new DisconnectResult($deleted, $failed, $rows);
    }

    /**
     * Sweeps one folder under its lease (Messenger {@see SyncMailboxFolder}).
     *
     * @throws MailboxGrantFailure the mailbox was paused (the handler acknowledges the message)
     * @throws MailboxProviderFailure transient only; a refusal is recorded on the folder ({@see MailboxFolderSyncFailedEvent})
     */
    public function sweepFolder(MailboxId $mailbox, string $folderKey): void
    {
        $context = $this->active($mailbox);
        if ($context === null) {
            return;
        }
        [$settings, $gateway, $session] = $context;
        $folder                         = $settings->folder($folderKey);
        if (!$folder instanceof FolderRef) {
            $this->store->deleteCursor($mailbox, $folderKey);

            return;
        }
        $missing = $this->store->missingFolder($mailbox, $folder->key);
        if ($missing === false) {
            // 2.13.0: the folder is gone and the host knows it: no provider call until it asks for one more check.
            return;
        }
        $this->store->ensureCursor($mailbox, $folder->key);
        $owner = bin2hex(random_bytes(16));
        if (!$this->store->acquireLease($mailbox, $folder->key, $owner, $this->options->leaseSeconds)) {
            // Another worker sweeps this folder: it sweeps once more when it finishes (no notification is lost).
            $this->store->requestRerun($mailbox, $folder->key);

            return;
        }
        $again   = false;
        $checked = false;

        try {
            // The account behind the token is checked on every run (audit ZAT-L1): a token of another account never
            // pages this folder; the fetches the run enqueues inherit the check.
            if ($this->checkAccount($settings, $gateway, $session)) {
                // 2.19.0: first what waited for the end of a pause (it does not depend on the cursor).
                $again = $this->release($settings, $folder, $owner);
                $again = $this->page($settings, $gateway, $session, $folder, $owner) || $again;
                // Audit ZOE-L1: a cursor lost twice ends the run without an answer about the folder.
                $checked = $missing !== true || $this->store->missingFolder($mailbox, $folder->key) === null;
            }
        } catch (MailboxGrantFailure $failure) {
            $this->grantFailed($mailbox, $settings->provider, $failure->reason);

            throw $failure;
        } catch (MailboxProviderFailure $failure) {
            if ($failure->isRetryable()) {
                throw $failure;
            }
            // Audit ZAT-R1: a refusal that would stop this folder forever is recorded on its cursor (one event per
            // transition, shown by status(), cleared by the next good sweep) and the sweep is acknowledged.
            // Request 2026-11-29: the provider's error code is kept (`refused:<code>`) so a refused filter can be told
            // from a missing licence; the log names the operation, the status and the code only (no URL, id or address).
            // 2.13.0: a folder that no longer exists has its own reason and is not asked for again. Only the run that
            // still holds the lease records a refusal: a stalled one never stops a folder another worker has just
            // synced, nor replaces its `folder_missing` (audit ZOE-L3).
            $checked = true;
            $gone    = $failure->reason === MailboxProviderFailure::FOLDER_MISSING;
            $code    = $this->safeCode($failure->providerCode);
            if ($this->store->markFolderError($mailbox, $folder->key, $this->folderError($failure->reason, $code), $owner)) {
                $this->logger?->warning($gone ? 'Mailbox folder no longer exists; it is not synced until the host changes its settings or asks again.' : 'Mailbox folder sweep refused by the provider; the folder is not synced until it recovers.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'reason' => $failure->reason, 'operation' => $this->safeCode($failure->operation), 'status' => $failure->status, 'graph_code' => $code]);
                $this->events?->dispatch(new MailboxFolderSyncFailedEvent($mailbox, $folder, $failure->reason, $code));
            }
        } finally {
            if ($this->store->releaseLease($mailbox, $folder->key, $owner) || $again) {
                $this->bus->dispatch(new SyncMailboxFolder($mailbox->value, $folder->key));
            } elseif ($missing === true && !$checked) {
                // The check the host asked for got no answer (throttled, no token…): the next scheduled sweep does it.
                $this->store->requestMissingFolderCheck($mailbox, $folder->key);
            }
        }
        if ($missing === true && $this->hasNotifications($settings) && $this->store->missingFolder($mailbox, $folder->key) === null) {
            // The folder is back: it has had no subscription since it went missing.
            $this->bus->dispatch(new RenewMailboxSubscriptions($mailbox->value));
        }
    }

    /**
     * Fetches one message, applies the exclusion policy and hands it to the sink (Messenger {@see FetchMailboxMessage}).
     * While the mailbox is paused the message is kept for the resume (2.19.0).
     *
     * @throws MailboxGrantFailure the mailbox was paused
     * @throws MailboxProviderFailure
     */
    public function fetchMessage(MailboxId $mailbox, string $folderKey, ProviderMessageId $message, MessageOrigin $origin): void
    {
        $nested  = $this->inTransaction();
        $context = $this->active($mailbox);
        if ($context === null) {
            $this->hold($mailbox, $folderKey, $message, $origin, $nested);

            return;
        }
        [$settings, $gateway, $session] = $context;
        $folder                         = $settings->folder($folderKey);
        if (!$folder instanceof FolderRef) {
            return;
        }

        try {
            $this->deliver($settings, $gateway, $session, $folder, $message, $origin, true);
        } catch (MailboxGrantFailure $failure) {
            $this->hold($mailbox, $folderKey, $message, $origin, $nested);

            throw $failure;
        }
    }

    /**
     * Fetches a message this mailbox sent and hands it to the sink as {@see MessageOrigin::SentCopy} (Messenger
     * `DeliverSentCopy`, Q-MB-6): read from Sent Items whether or not that folder is followed (Graph immutable ids keep
     * the draft's id), without the exclusion policy (the mailbox's own send, design section 17). False when the message
     * is not there yet (the handler tries again later). While the mailbox is paused the copy is kept for the resume
     * (2.19.0; true).
     *
     * @throws MailboxGrantFailure the mailbox was paused
     * @throws MailboxProviderFailure
     */
    public function deliverSentCopy(MailboxId $mailbox, ProviderMessageId $message): bool
    {
        $nested  = $this->inTransaction();
        $context = $this->active($mailbox);
        if ($context === null) {
            $this->hold($mailbox, FolderRef::sentItems()->key, $message, MessageOrigin::SentCopy, $nested);

            return true;
        }
        if ($context[1] instanceof SendOnlyMailboxGatewayInterface) {
            // A send-only mailbox has no inbox to read the copy from (phase B2); nothing is enqueued for it anyway.
            return true;
        }
        if (!$this->store->isSentMessage($mailbox, $message->value)) {
            // Audit ZAV-I2: only a message MailKit sent (a `sent` row with this id) skips the exclusion policy.
            $this->logger?->warning('Mailbox sent copy dropped: no send of this mailbox has that id.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);

            return true;
        }
        [$settings, $gateway, $session] = $context;

        // 2.11.0: the writer recorded with the send travels on the copy (`SyncedMessage::$onBehalfOf`).
        try {
            return $this->deliver($settings, $gateway, $session, FolderRef::sentItems(), $message, MessageOrigin::SentCopy, false, $this->store->writerOfSentMessage($mailbox, $message->value));
        } catch (MailboxGrantFailure $failure) {
            $this->hold($mailbox, FolderRef::sentItems()->key, $message, MessageOrigin::SentCopy, $nested);

            throw $failure;
        }
    }

    /**
     * Keeps a fetch or a sent copy that cannot run now (2.19.0): the mailbox is paused, by the host or by a grant failure,
     * or its provider has no gateway (a configuration fault; logged). Dropped when MailKit does not have the mailbox, or
     * when the directory no longer knows it (a null is final: its rows go too, as for an active one). A directory that
     * throws says nothing: the work is kept.
     */
    private function hold(MailboxId $mailbox, string $folderKey, ProviderMessageId $message, MessageOrigin $origin, bool $nested): void
    {
        $row = $this->store->mailbox($mailbox);
        if ($row === null) {
            return;
        }

        $gone = false;

        try {
            $settings = $this->directory->mailbox($mailbox);
            $gone     = !$settings instanceof MailboxSettings;
        } catch (Throwable $failure) {
            if ($nested && StorageConflicts::isConflict($failure)) {
                throw $failure;
            }
            $settings = null;
        }
        if ($gone) {
            $this->disconnect($mailbox);

            return;
        }
        if ($settings instanceof MailboxSettings && $row['status'] === MailboxStatus::Active && !isset($this->gateways[$settings->provider->value])) {
            $this->logger?->warning('Mailbox message waits: the provider of the mailbox is not enabled.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'provider' => $settings->provider->value]);
        }
        if ($this->store->hold($mailbox, $folderKey, $message->value, $origin) === null) {
            $this->logger?->warning('Mailbox message lost: it cannot be fetched now and the table that keeps it does not exist; run nowo:mail-kit:mailbox:schema.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);
        }
    }

    /**
     * Queues again what was kept during a pause (2.19.0): the work of this folder and of folders that are not followed (a
     * sent copy when Sent Items is not; a fetch of such a folder is dropped). Each row is deleted after its message is
     * queued (at least once; the sink deduplicates). Runs under the lease, after the account check. True when more is
     * left (one more sweep).
     */
    private function release(MailboxSettings $settings, FolderRef $folder, string $owner): bool
    {
        $mailbox  = $settings->id;
        $followed = [];
        foreach ($settings->folders as $one) {
            $followed[] = $one->key;
        }
        for ($batch = 0; $batch < $this->options->maxPagesPerRun; ++$batch) {
            $held = $this->store->held($mailbox, $folder->key, $followed, $this->options->pageSize);
            foreach ($held as $work) {
                if ($work['origin'] === MessageOrigin::SentCopy) {
                    // Before the row that protects the send from the purge goes.
                    $this->store->renewSentMessage($mailbox, $work['message']);
                    $this->bus->dispatch(new DeliverSentCopy($mailbox->value, $work['message']));
                } elseif ($settings->folder($work['folder']) instanceof FolderRef) {
                    $this->bus->dispatch(new FetchMailboxMessage($mailbox->value, $work['folder'], $work['message'], $work['origin']->value));
                }
                $this->store->forgetHeld($mailbox, $work['hash'], $work['token']);
            }
            if (count($held) < $this->options->pageSize) {
                return false;
            }
            if (!$this->store->extendLease($mailbox, $folder->key, $owner, $this->options->leaseSeconds) || ($this->store->mailbox($mailbox)['status'] ?? null) !== MailboxStatus::Active) {
                // Another worker took over, or a new pause: the next sweep goes on.
                return false;
            }
        }

        return true;
    }

    /**
     * Fetch, exclusion (when `$exclude`), normalisation and sink; false when the message is gone.
     *
     * @param OnBehalfOf|null $writer the writer of a sent copy (2.11.0)
     *
     * @throws MailboxGrantFailure the mailbox was paused
     * @throws MailboxProviderFailure
     */
    private function deliver(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, FolderRef $folder, ProviderMessageId $message, MessageOrigin $origin, bool $exclude, ?OnBehalfOf $writer = null): bool
    {
        $mailbox = $settings->id;

        try {
            $fetched = $gateway->fetch($session, $folder, $message);
            if (!$fetched instanceof FetchedMessage) {
                $this->logger?->info('Mailbox message gone before it was read.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);

                return false;
            }
            if ($exclude && $this->exclusion->decide($fetched->envelope)->isExcluded()) {
                $this->logger?->info('Mailbox message excluded by the host policy.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);

                return true;
            }
            $synced = $gateway->normalize($session, $fetched, $gateway->attachments($session, $fetched), $origin);
            if ($writer instanceof OnBehalfOf) {
                $synced = $synced->withOnBehalfOf($writer);
            }
            if ($this->tracker instanceof EmailTracker) {
                // Audit ZFX-M2 / V-M1: whatever the folder or origin (a sent copy, a reply quoting the send, a message filed
                // elsewhere), the team reading it never counts as the recipient's open or click.
                $links  = $this->store->linksFor($mailbox, $this->tracker->linkCandidates($synced->html, $synced->text));
                $clean  = $this->tracker->untrack($synced->html, $synced->text, $links);
                $synced = $clean['html'] === $synced->html && $clean['text'] === $synced->text ? $synced : $synced->withBodies($clean['text'], $clean['html'], $links === [] ? $synced->snippet : strtr($synced->snippet, $links));
            }
        } catch (MailboxGrantFailure $failure) {
            $this->grantFailed($mailbox, $settings->provider, $failure->reason);

            throw $failure;
        }
        $outcome = $this->sink->store($synced);
        $this->logger?->info('Mailbox message delivered to the sink.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'outcome' => $outcome->value, 'origin' => $origin->value, 'attachments' => count($synced->attachments)]);
        if ($outcome === StoreOutcome::Stored) {
            $this->reportUnavailable($mailbox, $folder, $message, $synced->attachments);
        }
        if ($gateway instanceof AcknowledgingMailboxGatewayInterface && $origin !== MessageOrigin::SentCopy) {
            // 2.12.0 (IMAP): only now that the host answered for it (stored or duplicate) is the message flagged and
            // moved; a failure is retried and the redelivery is a duplicate for the sink.
            try {
                $gateway->acknowledge($session, $folder, $message);
            } catch (MailboxGrantFailure $failure) {
                $this->grantFailed($mailbox, $settings->provider, $failure->reason);

                throw $failure;
            }
        }

        return true;
    }

    /**
     * 2.17.0: reports each attachment the provider answered with a permanent error, once (only for a message the sink
     * has just stored): one warning with ids and a stable fingerprint only, and {@see MailboxAttachmentUnavailableEvent}.
     *
     * @param list<AttachmentRef> $attachments
     */
    private function reportUnavailable(MailboxId $mailbox, FolderRef $folder, ProviderMessageId $message, array $attachments): void
    {
        foreach ($attachments as $attachment) {
            if (!$attachment->unavailable instanceof AttachmentUnavailableReason) {
                continue;
            }
            $event = new MailboxAttachmentUnavailableEvent($mailbox, $folder, $message, $attachment->id, $attachment->unavailable);
            $this->logger?->warning('Mailbox attachment unavailable at the provider; listed without its content and never read again.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'reason' => $attachment->unavailable->value, 'fingerprint' => $event->fingerprint]);
            $this->events?->dispatch($event);
        }
    }

    /**
     * Re-checks the account and creates / renews / recreates the subscriptions of one mailbox, deleting those of
     * folders no longer followed (Messenger {@see RenewMailboxSubscriptions}).
     *
     * @param string|null $reason null, {@see RenewMailboxSubscriptions::REAUTHORIZE} or ::REMOVED
     * @param string|null $subscriptionId the subscription a lifecycle event names
     *
     * @throws MailboxGrantFailure the mailbox was paused
     * @throws MailboxProviderFailure
     */
    public function renew(MailboxId $mailbox, ?string $reason = null, ?string $subscriptionId = null): void
    {
        $context = $this->active($mailbox);
        if ($context === null) {
            return;
        }
        [$settings, $gateway, $session] = $context;

        try {
            if (!$this->checkAccount($settings, $gateway, $session)) {
                return;
            }
            $this->ensureSubscriptions($settings, $gateway, $session, $reason, $subscriptionId);
        } catch (MailboxGrantFailure $failure) {
            $this->grantFailed($mailbox, $settings->provider, $failure->reason);

            throw $failure;
        }
    }

    /**
     * Renews every active mailbox of the enabled providers; returns the mailboxes that failed (one failure never
     * stops the others).
     *
     * @throws Throwable when the mailboxes of a provider cannot be read (after the other providers)
     */
    public function renewAll(): int
    {
        $round = $this->renewRound();
        if ($round->general instanceof Throwable) {
            throw $round->general;
        }

        return $round->failed;
    }

    /**
     * The round of {@see renewAll()} with its counts (2.18.1). Never throws.
     *
     * @internal
     */
    public function renewRound(): MailboxSweepRound
    {
        $nested  = $this->inTransaction();
        $done    = 0;
        $failed  = 0;
        $first   = null;
        $general = null;
        foreach ($this->syncedProviders() as $provider) {
            try {
                foreach ($this->activeMailboxes($provider) as $mailbox) {
                    try {
                        $this->renew($mailbox);
                        ++$done;
                    } catch (Throwable $failure) {
                        ++$failed;
                        $first ??= $failure;
                        $this->logger?->warning('Mailbox subscriptions not renewed.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
                        if ($nested && StorageConflicts::isConflict($failure)) {
                            $general ??= $failure;

                            break 2;
                        }
                    }
                }
            } catch (Throwable $failure) {
                $general ??= $failure;
                $this->notRead($provider, $failure);
                if ($nested && StorageConflicts::isConflict($failure)) {
                    break;
                }
            }
        }

        return new MailboxSweepRound($done, $failed, $first, $general);
    }

    /**
     * Enqueues a sweep of every followed folder of every active mailbox (the 5-minute schedule); returns the sweeps
     * enqueued. 2.18.1: one failing mailbox never stops the others.
     *
     * @throws Throwable a failure that is not about one mailbox ({@see sweepRound()}), or the first failure of a round
     *                   that enqueued nothing
     */
    public function sweepAll(): int
    {
        $round   = $this->sweepRound();
        $failure = $round->general ?? ($round->done === 0 ? $round->failure : null);
        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return $round->done;
    }

    /**
     * The round of {@see sweepAll()} with its counts (2.18.1). Never throws.
     *
     * - A mailbox fails when the directory throws for it or a folder of it cannot be enqueued: counted once, logged once
     *   (id and error class only); its other folders and the other mailboxes go on.
     * - The message transport is down: the round ends.
     * - On a synchronous transport, a transient failure of the provider (throttled, not answering, no token right now):
     *   the round ends for that provider, so it gets no more calls; the next provider goes on.
     * - The mailboxes of a provider cannot be read: the next provider goes on.
     * - 2.19.0: any storage conflict in a round that started inside an open transaction ends the round.
     *
     * @internal
     */
    public function sweepRound(): MailboxSweepRound
    {
        $nested  = $this->inTransaction();
        $done    = 0;
        $failed  = 0;
        $first   = null;
        $general = null;
        foreach ($this->syncedProviders() as $provider) {
            try {
                foreach ($this->activeMailboxes($provider) as $mailbox) {
                    try {
                        $settings = $this->directory->mailbox($mailbox);
                    } catch (Throwable $failure) {
                        ++$failed;
                        $first ??= $failure;
                        $this->logger?->warning(
                            $failure instanceof InvalidArgumentException
                                ? 'Mailbox not swept: the directory gave an invalid value; check its settings (for example, more than 100 folders).'
                                : 'Mailbox not swept: the directory could not give its settings.',
                            ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class],
                        );
                        if ($nested && StorageConflicts::isConflict($failure)) {
                            $general ??= $failure;

                            break 2;
                        }

                        continue;
                    }
                    $refused   = 0;
                    $error     = null;
                    $down      = null;
                    $transient = null;
                    foreach ($settings instanceof MailboxSettings && !$settings->paused ? $settings->folders : [] as $folder) {
                        try {
                            $this->bus->dispatch(new SyncMailboxFolder($mailbox->value, $folder->key));
                            ++$done;
                        } catch (Throwable $failure) {
                            if ($nested && StorageConflicts::isConflict($failure)) {
                                $general ??= $failure;

                                break 3;
                            }
                            $down = DispatchFailures::transportDown($failure);
                            if ($down instanceof Throwable) {
                                $general ??= $failure;

                                break;
                            }
                            ++$refused;
                            $error ??= $failure;
                            $transient = $this->transient($failure);
                            if ($transient instanceof Throwable) {
                                $general ??= $failure;

                                break;
                            }
                        }
                    }
                    if ($error instanceof Throwable) {
                        ++$failed;
                        $first ??= $error;
                        $this->logger?->warning('Mailbox not fully swept: a folder could not be enqueued.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $error::class, 'folders' => $refused]);
                    }
                    if ($down instanceof Throwable) {
                        $this->logger?->error('Mailbox sweep round ended: the message transport is down.', ['bundle' => 'NowoMailKitBundle', 'error' => $down::class]);

                        break 2;
                    }
                    if ($transient instanceof Throwable) {
                        $this->logger?->warning('Mailbox sweep round ended for a provider: it is throttling or not answering.', ['bundle' => 'NowoMailKitBundle', 'provider' => $provider->value, 'error' => $transient::class]);

                        break;
                    }
                }
            } catch (Throwable $failure) {
                $general ??= $failure;
                $this->notRead($provider, $failure);
                if ($nested && StorageConflicts::isConflict($failure)) {
                    break;
                }
            }
        }

        return new MailboxSweepRound($done, $failed, $first, $general);
    }

    /**
     * Grant failure: one conditional transition; its winner logs and dispatches {@see MailboxGrantFailedEvent}.
     */
    public function grantFailed(MailboxId $mailbox, MailboxProvider $provider, GrantFailureReason $reason): void
    {
        if (!$this->store->pauseGrant($mailbox, $reason)) {
            return;
        }
        $this->logger?->warning('Mailbox paused: the grant failed; nothing retries until the host resumes it.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'reason' => $reason->value]);
        $this->events?->dispatch(new MailboxGrantFailedEvent($mailbox, $provider, $reason));
    }

    /**
     * Settings, provider and a fresh session of an active mailbox, or null when the work must be dropped (unknown to
     * MailKit, paused, gone from the directory: then its rows are deleted, paused there: then paused here).
     *
     * @return array{0: MailboxSettings, 1: MailboxGatewayInterface, 2: MailboxSession}|null
     */
    public function active(MailboxId $mailbox): ?array
    {
        $found = $this->peek($mailbox);
        if ($found instanceof MailboxAbsence) {
            $this->absent($mailbox, $found);

            return null;
        }

        return $found;
    }

    /**
     * What {@see active()} writes for an answer of {@see peek()} without a session (2.19.0): the rows of a mailbox gone
     * from the directory are deleted; one paused there is paused here.
     */
    public function absent(MailboxId $mailbox, MailboxAbsence $absence): void
    {
        if ($absence === MailboxAbsence::GoneFromDirectory) {
            $this->disconnect($mailbox);
        } elseif ($absence === MailboxAbsence::PausedByHost) {
            $this->store->pauseByHost($mailbox);
        }
    }

    /**
     * Whether the operation that starts now is part of an open transaction (2.19.0). Its code of the host may meet a storage
     * conflict on this connection; MySQL and MariaDB then roll the whole transaction back, so going on would keep only what
     * follows: the conflict must reach the caller, who repeats the transaction. Asked at the start, never after the
     * failure: whoever met the deadlock may have closed the connection, and then no transaction is active any more.
     */
    private function inTransaction(): bool
    {
        return $this->store->connection()->isTransactionActive();
    }

    /**
     * The same answer as {@see active()} without its writes (2.19.0, the dry run of the purge): nothing is disconnected or
     * paused.
     *
     * @return array{0: MailboxSettings, 1: MailboxGatewayInterface, 2: MailboxSession}|MailboxAbsence
     */
    public function peek(MailboxId $mailbox): array|MailboxAbsence
    {
        $nested = $this->inTransaction();
        $row    = $this->store->mailbox($mailbox);
        if ($row === null || $row['status'] !== MailboxStatus::Active) {
            return MailboxAbsence::NotActive;
        }
        $settings = $this->directory->mailbox($mailbox);
        if (!$settings instanceof MailboxSettings) {
            return MailboxAbsence::GoneFromDirectory;
        }
        if ($settings->paused) {
            return MailboxAbsence::PausedByHost;
        }
        $gateway = $this->gateways[$settings->provider->value] ?? null;
        if (!$gateway instanceof MailboxGatewayInterface) {
            return MailboxAbsence::NotActive;
        }

        return [$settings, $gateway, new MailboxSession($mailbox, $settings->provider, $settings->address, $row['account_hash'], $this->tokens, $this->observer, $this->logger, $nested)];
    }

    /**
     * Pages of one folder under the lease; true when more pages remain after `max_pages_per_run` (one more sweep).
     */
    private function page(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, FolderRef $folder, string $owner): bool
    {
        $mailbox = $settings->id;
        $state   = $this->store->cursor($mailbox, $folder->key) ?? ['cursor' => null, 'version' => 0];
        $cursor  = $state['cursor'];
        $version = $state['version'];
        $origin  = MessageOrigin::Sync;
        $since   = $this->now() - MailboxSyncOptions::seconds($settings->initialWindow ?? $this->options->initialWindow);
        $last    = $cursor === null ? $this->store->lastCompleteSweep($mailbox, $folder->key) : null;
        if ($last !== null) {
            // 2.19.0: a resync that ended before its first page goes on as one; it is not a first sync.
            $origin = MessageOrigin::Resync;
            $since  = $this->resyncSince($mailbox, $last, $since);
        }
        for ($pages = 0; $pages < $this->options->maxPagesPerRun;) {
            try {
                $page = $gateway->changes($session, $folder, $cursor, $since, $this->options->pageSize);
            } catch (CursorExpired) {
                if ($origin === MessageOrigin::Resync || !$this->store->advanceCursor($mailbox, $folder->key, $owner, $version, null, $this->options->leaseSeconds, false)) {
                    return false;
                }
                ++$version;
                $cursor = null;
                $origin = MessageOrigin::Resync;
                $since  = $this->resyncSince($mailbox, $this->store->lastCompleteSweep($mailbox, $folder->key), $since);
                $this->logger?->notice('Mailbox folder cursor expired; resync from the resync window or the last complete sweep.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'since' => gmdate(DATE_ATOM, $since)]);
                $this->events?->dispatch(new MailboxResyncedEvent($mailbox, $folder));

                continue;
            }
            ++$pages;
            $known = $this->known($mailbox, $folder, $page, $session->stopOnConflict);
            foreach ($page->items as $item) {
                if ($item->removed) {
                    // Deleted or moved elsewhere (audit ZAT-L3): the sink must never treat a move as a deletion. The
                    // check is one provider call, so the lease is extended after it (audit ZAT-R2).
                    $reason = $gateway->stillExists($session, $item->id) ? RemovalReason::MovedOut : RemovalReason::Deleted;
                    if (!$this->store->extendLease($mailbox, $folder->key, $owner, $this->options->leaseSeconds)) {
                        return false;
                    }
                    if ($reason === RemovalReason::Deleted) {
                        // 2.11.0: the writer of a message sent on behalf is kept while the message exists.
                        $this->store->forgetWriterOfMessage($mailbox, $item->id->value);
                    }
                    $this->sink->removed($mailbox, $item->id, $folder, $reason);

                    continue;
                }
                if (isset($known[$item->id->value])) {
                    // The host already stores it in this folder (owner answer Q1): a change only; no fetch.
                    continue;
                }
                if ($item->hasEnvelope && $this->exclusion->decide(new MessageEnvelope($mailbox, $folder, $item->id, $item->from, $item->sender, null, null, $item->receivedAt, false))->isExcluded()) {
                    continue;
                }
                $this->bus->dispatch(new FetchMailboxMessage($mailbox->value, $folder->key, $item->id->value, $origin->value));
            }
            if (!$this->store->advanceCursor($mailbox, $folder->key, $owner, $version, $page->cursor, $this->options->leaseSeconds, $page->complete)) {
                // The lease expired and another worker took over: stop without writing (the fetches are idempotent).
                return false;
            }
            ++$version;
            $cursor = $page->cursor;
            if ($page->complete) {
                return false;
            }
        }

        return true;
    }

    /**
     * Start of the sweep after a lost cursor (2.19.0): the resync window or, when that is longer ago, the folder's last
     * complete sweep (a cursor lost during a long pause), at most the longest first-sync window. A folder that never had a
     * complete sweep was still in its first one, so its first-sync window counts.
     *
     * @param int|null $last end of the last complete sweep
     * @param int $first start of a first sync
     */
    private function resyncSince(MailboxId $mailbox, ?int $last, int $first): int
    {
        $now   = $this->now();
        $since = $now - MailboxSyncOptions::seconds($this->options->resyncWindow);
        if ($last === null) {
            return min($since, $first);
        }
        $limit = $now - MailboxSyncOptions::seconds($this->options->maxInitialWindow);
        if ($last < min($since, $limit)) {
            $this->logger?->warning('Mailbox folder resync does not reach its last complete sweep: messages between the two are not read.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'last_complete_sweep' => gmdate(DATE_ATOM, $last), 'since' => gmdate(DATE_ATOM, min($since, $limit))]);
        }

        return min($since, max($limit, $last - self::RESYNC_OVERLAP));
    }

    /**
     * Ids of the page's new or changed messages the host already stores in the folder (one call of the optional index
     * port per page); a failing port is logged and nothing counts as known (at least once).
     *
     * @return array<string, true>
     */
    private function known(MailboxId $mailbox, FolderRef $folder, ChangePage $page, bool $nested): array
    {
        $ids = [];
        foreach ($page->items as $item) {
            if (!$item->removed) {
                $ids[] = $item->id;
            }
        }
        if (!$this->index instanceof MailboxMessageIndexInterface || $ids === []) {
            return [];
        }

        try {
            $answer = $this->index->contains($mailbox, $folder, $ids);
        } catch (Throwable $failure) {
            if ($nested && StorageConflicts::isConflict($failure)) {
                throw $failure;
            }
            $this->logger?->warning('Mailbox message index failed; every message of the page is fetched.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);

            return [];
        }
        $asked = [];
        foreach ($ids as $id) {
            $asked[$id->value] = true;
        }
        $known = [];
        foreach ($answer as $id) {
            // Only ids of this page count (a host answer never adds work or skips another message).
            if ($id instanceof ProviderMessageId && isset($asked[$id->value])) {
                $known[$id->value] = true;
            }
        }

        return $known;
    }

    /**
     * Account check, cursors, subscriptions and the first sweep of an active mailbox (start / resume).
     */
    private function activate(MailboxSettings $settings, MailboxGatewayInterface $gateway): void
    {
        $mailbox = $settings->id;
        $session = new MailboxSession($mailbox, $settings->provider, $settings->address, $this->store->mailbox($mailbox)['account_hash'] ?? null, $this->tokens, $this->observer, $this->logger, $this->inTransaction());

        try {
            if (!$this->checkAccount($settings, $gateway, $session)) {
                return;
            }
            $this->reconcileSends($mailbox, $session->stopOnConflict);
            if ($gateway instanceof SendOnlyMailboxGatewayInterface) {
                // A send-only mailbox (phase B2) is active once its account is bound: nothing to sync.
                return;
            }
            foreach ($settings->folders as $folder) {
                $this->store->ensureCursor($mailbox, $folder->key);
                // 2.13.0: the host acted on the mailbox: a folder known to be missing is checked once more.
                $this->store->requestMissingFolderCheck($mailbox, $folder->key);
            }
            $this->ensureSubscriptions($settings, $gateway, $session, null, null);
        } catch (MailboxGrantFailure $failure) {
            $this->grantFailed($mailbox, $settings->provider, $failure->reason);

            return;
        }
        foreach ($settings->folders as $folder) {
            $this->bus->dispatch(new SyncMailboxFolder($mailbox->value, $folder->key));
        }
    }

    /**
     * Enqueues the reconcile of every key the mailbox left `sending` (a grant failure at the submit keeps it there;
     * audit ZBUv-L2), so a host that never sends with that key again still gets it settled. Best effort: a failed
     * enqueue is logged and the next send() with the key reconciles it.
     */
    private function reconcileSends(MailboxId $mailbox, bool $nested): void
    {
        try {
            foreach ($this->store->sendingKeys($mailbox) as $key) {
                $this->bus->dispatch(new ReconcileMailboxSend($mailbox->value, $key));
            }
        } catch (Throwable $failure) {
            if ($nested && StorageConflicts::isConflict($failure)) {
                throw $failure;
            }
            $this->logger?->warning('Mailbox send reconcile could not be enqueued on resume; the next send() with the key reconciles it.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
        }
    }

    /**
     * The account behind the token must have the directory's address and be the account first bound to the mailbox;
     * otherwise the mailbox is paused `AccountMismatch` (false). Runs before every sweep run, renewal and send.
     *
     * @throws MailboxGrantFailure the token itself was refused
     * @throws MailboxProviderFailure
     */
    public function checkAccount(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session): bool
    {
        $account = $gateway->account($session);
        if (!in_array($settings->address, $account->addresses, true) || !$this->store->bindAccount($settings->id, $account->id)) {
            $this->grantFailed($settings->id, $settings->provider, GrantFailureReason::AccountMismatch);

            return false;
        }

        return true;
    }

    /**
     * One subscription per followed folder (with a notification URL): created when missing or gone, renewed when it
     * expires within `renew_before` or a lifecycle event asks; those of folders no longer followed are deleted (with
     * their cursors). A refused creation (a personal account without subscriptions) leaves the folder sweep-only. A
     * folder known to be missing (2.13.0) gets no provider call: its row is dropped, the subscription ends by itself.
     */
    private function ensureSubscriptions(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, ?string $reason, ?string $subscriptionId): void
    {
        $mailbox = $settings->id;
        $current = [];
        foreach ($this->store->subscriptions($mailbox) as $subscription) {
            if ($settings->folder($subscription['folder_key']) instanceof FolderRef) {
                $current[$subscription['folder_key']] = $subscription;

                continue;
            }
            $this->dropSubscription($gateway, $session, $subscription['id']);
        }
        foreach ($this->store->cursors($mailbox) as $cursor) {
            if (!$settings->folder($cursor['folder_key']) instanceof FolderRef) {
                $this->store->deleteCursor($mailbox, $cursor['folder_key']);
            }
        }
        $url = $this->options->notificationUrl;
        if ($url === null || !$this->hasNotifications($settings)) {
            // 2.12.0: a provider without change notifications (IMAP) is swept only.
            return;
        }
        $now    = $this->now();
        $expiry = $now + $this->options->subscriptionMinutes * 60;
        foreach ($settings->folders as $folder) {
            $subscription = $current[$folder->key] ?? null;
            if ($this->store->missingFolder($mailbox, $folder->key) !== null) {
                if ($subscription !== null) {
                    $this->store->deleteSubscription($subscription['id']);
                }

                continue;
            }
            $named = $subscription !== null && $subscriptionId !== null && $subscription['id'] === $subscriptionId;
            if ($subscription !== null && $named && $reason === RenewMailboxSubscriptions::REMOVED) {
                $this->store->deleteSubscription($subscription['id']);
                $subscription = null;
            }
            if ($subscription !== null && (!$named || $reason !== RenewMailboxSubscriptions::REAUTHORIZE) && $subscription['expires_at'] > $now + MailboxSyncOptions::seconds($this->options->renewBefore)) {
                continue;
            }
            if ($subscription !== null) {
                $renewed = $gateway->renew($session, $subscription['id'], $expiry);
                if ($renewed !== null) {
                    $this->store->updateSubscriptionExpiry($subscription['id'], $renewed);

                    continue;
                }
                $this->store->deleteSubscription($subscription['id']);
            }

            try {
                $clientState = bin2hex(random_bytes(32));
                $remote      = $gateway->subscribe($session, $folder, $url, $clientState, $expiry);
            } catch (MailboxProviderFailure $failure) {
                if ($failure->isRetryable()) {
                    throw $failure;
                }
                $this->logger?->notice('Mailbox subscription refused by the provider; the folder is synced by the sweep only.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'status' => $failure->status]);

                continue;
            }
            $this->store->saveSubscription($remote->id, $mailbox, $folder->key, $clientState, $remote->expiresAt);
        }
    }

    /**
     * Whether the folders of this mailbox get subscriptions: a notification URL and a provider that notifies.
     */
    private function hasNotifications(MailboxSettings $settings): bool
    {
        return $this->options->notificationUrl !== null && $settings->provider->hasChangeNotifications();
    }

    /**
     * Deletes a subscription at the provider (best effort) and here.
     */
    private function dropSubscription(MailboxGatewayInterface $gateway, MailboxSession $session, string $subscriptionId): void
    {
        try {
            $gateway->unsubscribe($session, $subscriptionId);
        } catch (MailboxProviderFailure) {
            // Best effort: it expires by itself; its notifications are refused once the row is gone.
        }
        $this->store->deleteSubscription($subscriptionId);
    }

    /**
     * The settings within the configured bounds (a host bug otherwise).
     *
     * @throws InvalidArgumentException
     */
    private function assertSettings(MailboxSettings $settings): void
    {
        if (count($settings->folders) > $this->options->maxFolders) {
            throw new InvalidArgumentException('The mailbox follows more folders than nowo_mail_kit.mailboxes.max_folders allows.');
        }
        if ($settings->initialWindow !== null && MailboxSyncOptions::seconds($settings->initialWindow) > MailboxSyncOptions::seconds($this->options->maxInitialWindow)) {
            throw new InvalidArgumentException('The mailbox initial window exceeds nowo_mail_kit.mailboxes.sync.max_initial_window.');
        }
    }

    /**
     * The gateway of an enabled provider.
     *
     * @throws MailboxProviderFailure for a provider that is not enabled (Gmail in 2.5.0)
     */
    private function gateway(MailboxProvider $provider): MailboxGatewayInterface
    {
        $gateway = $this->gateways[$provider->value] ?? null;
        if (!$gateway instanceof MailboxGatewayInterface) {
            throw new MailboxProviderFailure('The mailbox provider "' . $provider->value . '" is not enabled.', MailboxProviderFailure::REFUSED);
        }

        return $gateway;
    }

    /**
     * The enabled providers that sync: a send-only one (phase B2) has nothing to renew or sweep, and its grant is checked
     * before every send.
     *
     * @return list<MailboxProvider>
     */
    private function syncedProviders(): array
    {
        $providers = [];
        foreach ($this->gateways as $gateway) {
            if (!$gateway instanceof SendOnlyMailboxGatewayInterface) {
                $providers[] = $gateway->provider();
            }
        }

        return $providers;
    }

    /**
     * Active mailboxes of a provider that MailKit holds as active.
     *
     * @return iterable<MailboxId>
     */
    private function activeMailboxes(MailboxProvider $provider): iterable
    {
        foreach ($this->directory->activeMailboxes($provider) as $mailbox) {
            if (($this->store->mailbox($mailbox)['status'] ?? null) === MailboxStatus::Active) {
                yield $mailbox;
            }
        }
    }

    /**
     * Logs that the mailboxes of a provider could not be read: the host's list or MailKit's own table (2.18.1).
     */
    private function notRead(MailboxProvider $provider, Throwable $failure): void
    {
        $this->logger?->error('Active mailboxes of a provider could not be read; the rest of them are not in this round.', ['bundle' => 'NowoMailKitBundle', 'provider' => $provider->value, 'error' => $failure::class]);
    }

    /**
     * The transient failure of the provider or of the token behind a failed dispatch, or null (2.18.1).
     */
    private function transient(Throwable $failure): ?Throwable
    {
        return DispatchFailures::find($failure, static fn (Throwable $cause): bool => $cause instanceof MailboxTokenUnavailable || ($cause instanceof MailboxProviderFailure && $cause->isRetryable()));
    }

    /**
     * The folder sync error of a refusal: its kind, then `:` and the provider code when there is one, cut to the
     * `sync_error` column ({@see MailboxStore::SYNC_ERROR_LENGTH}).
     */
    private function folderError(string $reason, ?string $code): string
    {
        return substr($reason . ($code !== null ? ':' . $code : ''), 0, MailboxStore::SYNC_ERROR_LENGTH);
    }

    /**
     * A provider error code or operation name kept only as a short token (letters, digits, `.`, `_`, `-`; 1 to 80).
     */
    private function safeCode(?string $value): ?string
    {
        return $value !== null && preg_match('/^[A-Za-z0-9._-]{1,80}\z/', $value) === 1 ? $value : null;
    }

    private function time(?int $timestamp): ?DateTimeImmutable
    {
        return $timestamp !== null ? new DateTimeImmutable('@' . $timestamp) : null;
    }

    private function now(): int
    {
        return ($this->clock ?? new NativeClock())->now()->getTimestamp();
    }
}
