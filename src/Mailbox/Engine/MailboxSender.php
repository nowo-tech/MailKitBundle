<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use Nowo\MailKitBundle\Concurrency\StorageConflicts;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxNotActive;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendFailed;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendInProgress;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendKeyConflict;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxSendOutcomeUnknown;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxTokenUnavailable;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\DeliverSentCopy;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Messenger\ReconcileMailboxSend;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxPurgeRun;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Port\MailboxSignatureProviderInterface;
use Nowo\MailKitBundle\Mailbox\Port\MailboxTrackingPolicyInterface;
use Nowo\MailKitBundle\Mailbox\Service\MailboxSenderInterface;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MailboxSettings;
use Nowo\MailKitBundle\Mailbox\Value\MailboxTrackingCandidate;
use Nowo\MailKitBundle\Mailbox\Value\OnBehalfOf;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingKind;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Mailbox\Value\SentMessage;
use Nowo\MailKitBundle\Mailbox\Value\ThreadKey;
use Nowo\MailKitBundle\Tracking\EmailTracker;
use Nowo\MailKitBundle\Tracking\TrackedBody;
use Nowo\MailKitBundle\Tracking\TrackingDecision;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

use function array_keys;
use function array_values;
use function bin2hex;
use function count;
use function hash;
use function hash_equals;
use function htmlspecialchars;
use function intdiv;
use function is_array;
use function mb_check_encoding;
use function mb_strlen;
use function nl2br;
use function preg_match;
use function random_bytes;
use function str_replace;
use function strlen;
use function strrchr;
use function strtolower;
use function substr;

use const ENT_HTML5;
use const ENT_QUOTES;

/**
 * Default {@see MailboxSenderInterface} (2.5.0 part 2, design sections 6.5 and 9.4): draft + send from a delegated
 * mailbox, at most once per idempotency key. Stateless (FrankenPHP worker mode): every call reads the directory and
 * the key's row again and builds its own session.
 *
 * The key's row moves by conditional statements only ({@see SendState}); every statement changes the claim token, the
 * state or `row_version`, so MySQL / MariaDB count the row they match (audit ZAT-R4):
 *
 * 1. **Claim**: insert `drafting` with a random claim token (a caught duplicate key reads the row instead).
 * 2. **Account check** (every send): a token of another account pauses the mailbox `AccountMismatch`; nothing is sent.
 * 3. **Draft**: create it, store its id on the row (held by the token), put the recipients / body on it, upload the
 *    attachments (each chunk extends the claim; a lost claim ends the upload). Any failure here deletes the draft (only
 *    after reading it as a draft) and the row becomes `released` (transient, grant, token: the next call takes it over
 *    at once) or `failed` (a definite refusal).
 * 4. **`sending`** is written before the submit. From then on only that draft is ever submitted again for the key.
 * 5. **Submit**, one request at a time: before each (the retry after a 401 too) the token is fetched, the submit
 *    window checked (at most `send.stale_claim_seconds / 2` after `sending` was written) and the claim renewed by a
 *    conditional heartbeat (audit ZAV-L1). A failure of any kind is followed by a read of the draft state: sent → `sent`; still a draft after a
 *    definite 4xx → `failed`; gone → `unknown`; still a draft after an ambiguous answer, or unreadable → stays
 *    `sending`, {@see MailboxSendInProgress} with `reconciling`, and a delayed `ReconcileMailboxSend`.
 * 6. **Reconcile** (a later send() with the key, or the delayed message) of a `sending` row with no progress for
 *    `send.stale_claim_seconds`: take it over (one winner), read the draft state; sent → `sent`, still a draft → submit
 *    that same draft again, gone → `unknown`; after `send.max_attempts` takeovers → `unknown`. One draft item is
 *    delivered at most once, so no path sends twice.
 * 7. **Sent**: `DeliverSentCopy` is enqueued (Q-MB-6). Delegated sends are not written to the sent-mail log (Q-MB-14).
 *
 * A second call with the same key: `sent` → the stored ids with `replayed: true`; `failed` / `unknown` → the same
 * exception; in flight → {@see MailboxSendInProgress}; another message → {@see MailboxSendKeyConflict}.
 *
 * **Send-only providers** (phase B2: Gmail, {@see SendOnlyMailboxGatewayInterface}) have no draft and cannot read the
 * mailbox, so the same row and claim run a shorter path: only new messages (a reply or forward is refused before the
 * claim); claim → account check → message built in memory → `sending` (with its Message-ID) → one submit (heartbeat and
 * submit window as above; one retry after a 401 with a fresh token). A 4xx answer proves nothing was sent: a grant,
 * scope or token failure, a rate limit or a passed submit window → `released` (the next call sends; a grant failure
 * pauses the mailbox first), another refusal → `failed`. Any other failure (transport, timeout, 5xx, a 2xx without a
 * usable id) cannot be checked → `unknown`, never sent again; a `sending` row left by a crash becomes `unknown` once
 * stale. No sent copy is delivered (no inbox).
 *
 * **Sent on behalf, signature, tracking** (2.11.0, D-20261129-15, Beacon spec 254 FR-022): before the claim the host's
 * {@see MailboxSignatureProviderInterface} signs a message that names a writer (`OutgoingMailboxMail::$onBehalfOf`). After
 * the claim, by the holder of the key and before anything reaches the provider: the writer is recorded
 * (`mail_kit_mailbox_send_writer`), and a message with an HTML body and one recipient goes through the host's
 * {@see MailboxTrackingPolicyInterface} and MailKit's {@see EmailTracker} (sanitised here, links rewritten, pixel
 * appended; the send id derives from the mailbox and the key, so a retry never stores a second tracking row). The
 * writer's display name is written as `send.on_behalf_header` when configured. A failure of these steps releases the
 * key like any failure before the submit (a tracking failure other than a lock conflict only sends the message
 * untracked). The result carries the key and the tracking send id.
 */
final readonly class MailboxSender implements MailboxSenderInterface
{
    /** Rows {@see purgeOrphanDrafts()} reads per batch. */
    private const ORPHAN_DRAFT_BATCH = 500;

    /** Batches {@see purgeOrphanDrafts()} works through in one run, at most (2.18.1). */
    private const MAX_ORPHAN_DRAFT_BATCHES = 50;

    /**
     * @param MessageBusInterface $bus bus of `DeliverSentCopy` and `ReconcileMailboxSend` (`mailboxes.bus`)
     * @param EmailTracker|null $tracker 2.11.0: MailKit's tracker (`tracking.enabled`), with `$trackingPolicy`
     * @param MailboxTrackingPolicyInterface|null $trackingPolicy 2.11.0: `mailboxes.tracking_policy`; null = never tracked
     * @param MailHtmlSanitizer|null $sanitizer 2.11.0: the outgoing sanitiser of the gateways (a tracked body is sanitised
     *                                          here, before its pixel is added)
     * @param MailboxSignatureProviderInterface|null $signatures 2.11.0: `mailboxes.signature_provider`
     * @param string|null $onBehalfHeader 2.11.0: `mailboxes.send.on_behalf_header` (an `X-` header name), or null
     * @param bool $onBehalfHeaderOnReplies 2.11.0: `mailboxes.send.on_behalf_header_on_replies`
     */
    public function __construct(
        private MailboxSyncEngine $engine,
        private MailboxStore $store,
        private MessageBusInterface $bus,
        private MailboxSendOptions $options = new MailboxSendOptions(),
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
        private ?EmailTracker $tracker = null,
        private ?MailboxTrackingPolicyInterface $trackingPolicy = null,
        private ?MailHtmlSanitizer $sanitizer = null,
        private ?MailboxSignatureProviderInterface $signatures = null,
        private ?string $onBehalfHeader = null,
        private bool $onBehalfHeaderOnReplies = false,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function send(MailboxId $mailbox, OutgoingMailboxMail $mail): SentMessage
    {
        $sent = $this->sendOnce($mailbox, $mail);
        // Audit ZFX-L1: the id of the body this call sent; a stored row is looked up only for a replayed key.
        $tracking = $sent->replayed ? $this->trackingSendId($mailbox, $mail) : $sent->trackingSendId;

        return new SentMessage($sent->id, $sent->internetMessageId, $sent->providerThreadId, $sent->threadKey, $sent->sentAt, $sent->replayed, $mail->idempotencyKey, $tracking);
    }

    /**
     * The send itself (2.5.0 flow; 2.11.0: the signature is added before the claim).
     */
    private function sendOnce(MailboxId $mailbox, OutgoingMailboxMail $mail): SentMessage
    {
        $this->checkLimits($mail);
        $this->assertOutsideTransaction();
        $context = $this->engine->active($mailbox);
        if ($context === null) {
            throw new MailboxNotActive($this->engine->status($mailbox)->status);
        }
        [$settings, $gateway, $session] = $context;
        if ($settings->provider->isReadOnly()) {
            throw new InvalidArgumentException('This mailbox is read-only (' . $settings->provider->value . '): MailKit only syncs it; send through the Mailer (SMTP).');
        }
        if ($gateway instanceof SendOnlyMailboxGatewayInterface && $mail->kind !== OutgoingKind::New) {
            throw new InvalidArgumentException('This mailbox is send-only (' . $settings->provider->value . ', no inbox): MailKit cannot read the original of a reply or forward, so only new messages are sent.');
        }
        $key                  = $mail->idempotencyKey;
        $hash                 = $mail->fingerprint();
        [$signed, $signature] = $this->signed($mailbox, $mail);
        // Audit ZFX-L5: the signed bodies keep the configured limits too.
        $this->checkLimits($signed, strlen((string) $signature));
        $token = $this->token();
        if ($this->store->claimSend($mailbox, $key, $hash, $token)) {
            return $this->composeAny($settings, $gateway, $session, $signed, $token, null, $signature);
        }
        $row = $this->store->sendRow($mailbox, $key);
        if ($row === null) {
            // Purged or disconnected between the two statements: a retry claims it again.
            throw new MailboxSendInProgress();
        }
        if (!hash_equals($row['payload_hash'], $hash)) {
            throw new MailboxSendKeyConflict();
        }

        return match ($row['status']) {
            SendState::Sent    => $this->sentMessage($row, true, $settings->provider),
            SendState::Failed  => throw new MailboxSendFailed($row['reason'] ?? MailboxProviderFailure::REFUSED),
            SendState::Unknown => throw new MailboxSendOutcomeUnknown(),
            SendState::Sending => $gateway instanceof SendOnlyMailboxGatewayInterface ? $this->settleDirect($settings, $key, $row) : $this->reconcileRow($settings, $gateway, $session, $key, $row),
            SendState::Drafting,
            SendState::Released => $this->takeOverDraft($settings, $gateway, $session, $signed, $row, $signature),
        };
    }

    /**
     * Reconciles a `sending` key in the background (Messenger `ReconcileMailboxSend`): true when nothing more is to be
     * done (settled, not `sending`, or the mailbox is not active: then the next send() with the key reconciles it), false
     * to try again later.
     *
     * @throws MailboxGrantFailure the mailbox was paused
     * @throws LogicException called inside a transaction on the mailbox connection
     */
    public function reconcile(MailboxId $mailbox, string $key): bool
    {
        $this->assertOutsideTransaction();
        $row = $this->store->sendRow($mailbox, $key);
        if ($row === null || $row['status'] !== SendState::Sending) {
            return true;
        }
        if ($row['updated_at'] >= $this->staleBefore()) {
            return false;
        }
        $context = $this->engine->active($mailbox);
        if ($context === null) {
            return true;
        }
        [$settings, $gateway, $session] = $context;

        try {
            $gateway instanceof SendOnlyMailboxGatewayInterface ? $this->settleDirect($settings, $key, $row) : $this->reconcileRow($settings, $gateway, $session, $key, $row);
        } catch (MailboxSendInProgress) {
            return false;
        } catch (MailboxSendFailed|MailboxSendOutcomeUnknown) {
            return true;
        }

        return true;
    }

    /**
     * Deletes the drafts that settled rows (`released`, `failed`) not updated since `$before` still name, each only
     * after Graph reads it as a draft (audit ZAV-I4; `nowo:mail-kit:mailbox:purge --drafts`). A draft that reads as sent
     * is left alone. A row whose draft is dealt with (deleted, gone or sent) forgets its id; a paused mailbox, an unreadable
     * state or a failure keeps it, and `purgeSends(…, keepDrafts: true)` keeps such rows so the next purge retries them.
     * Returns the drafts deleted.
     *
     * 2.17.0 (LH-PURGE-HOOKS): the run's hold hook is asked for the mailboxes of the batch (again with the next rows
     * while a full batch has kept mailboxes, so they never block the others), and once more for each draft right before
     * it is deleted: the provider calls take time and cannot run in a transaction (2.19.0: also right before a mailbox
     * that the directory no longer knows is disconnected, which deletes all its rows). The drafts of a kept mailbox are left
     * alone (counted on `$run`), and their rows stay for the next run.
     *
     * 2.18.1: a mailbox that cannot be read (the directory throws for it) keeps its drafts and rows, is logged once and
     * counted on `$run`; the others go on. While a full batch has such mailboxes, the next rows are read without them, up
     * to {@see MAX_ORPHAN_DRAFT_BATCHES} batches; no row is tried twice in a run.
     *
     * 2.19.0: in a dry run (`$run->dryRun`) the same rows are read, but nothing is deleted, forgotten, paused or
     * disconnected; the drafts that would be deleted, and the send rows that would then go, are counted on `$run`. With
     * `$run->only` only that mailbox is read.
     *
     * @param MailboxPurgeRun|null $run the run's hold hook and counters (null: keeps nothing)
     */
    public function purgeOrphanDrafts(int $before, ?MailboxPurgeRun $run = null): int
    {
        $deleted = 0;
        $held    = [];
        $run ??= new MailboxPurgeRun();
        $unread  = [];
        $seen    = [];
        $absent  = [];
        $batches = 0;
        do {
            $known = count($unread);
            do {
                $rows = $this->store->orphanDrafts($before, self::ORPHAN_DRAFT_BATCH, array_keys($held + $unread), $run->only);
                $ids  = [];
                foreach ($rows as $row) {
                    $ids[$row['mailbox_id']] = $row['mailbox_id'];
                }
                $newlyHeld = $run->held(array_values($ids), $this->store->connection());
                $held += $newlyHeld;
            } while ($newlyHeld !== [] && count($rows) === self::ORPHAN_DRAFT_BATCH);
            foreach ($rows as $row) {
                $key = $row['mailbox_id'] . "\n" . $row['idempotency_key'];
                if (isset($held[$row['mailbox_id']]) || isset($unread[$row['mailbox_id']]) || isset($absent[$row['mailbox_id']]) || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $mailbox    = new MailboxId($row['mailbox_id']);

                try {
                    $context = $this->engine->peek($mailbox);
                } catch (Throwable $failure) {
                    $unread[$row['mailbox_id']] = true;
                    $this->notRead($run, $mailbox, $failure);

                    continue;
                }
                if (!is_array($context)) {
                    if ($context === MailboxAbsence::GoneFromDirectory) {
                        // 2.19.0: the disconnect deletes every row, so a hold placed since the batch was asked counts.
                        $held += $run->held([$row['mailbox_id']], $this->store->connection());
                        if (isset($held[$row['mailbox_id']])) {
                            continue;
                        }
                    }
                    if ($run->dryRun) {
                        if ($context === MailboxAbsence::GoneFromDirectory) {
                            $run->goneFromDirectory($mailbox->value);
                        }
                    } else {
                        try {
                            $this->engine->absent($mailbox, $context);
                        } catch (Throwable $failure) {
                            $unread[$row['mailbox_id']] = true;
                            $this->notRead($run, $mailbox, $failure);

                            continue;
                        }
                    }
                    $absent[$row['mailbox_id']] = true;

                    continue;
                }
                [, $gateway, $session] = $context;
                $draft                 = new ProviderMessageId($row['draft']);

                try {
                    $state = $gateway->draftState($session, $draft);
                    if ($state === DraftState::Unreadable) {
                        $run->unreadable();

                        continue;
                    }
                    if ($run->dryRun) {
                        $deleted += $this->countDraft($run, $mailbox, $state);

                        continue;
                    }
                    $held += $run->held([$row['mailbox_id']], $this->store->connection());
                    if (isset($held[$row['mailbox_id']])) {
                        continue;
                    }
                    if ($state === DraftState::Draft) {
                        $gateway->deleteDraft($session, $draft);
                        ++$deleted;
                    }
                    // Deleted, gone or sent by hand: nothing left to retry, so the row may be purged.
                    $this->store->forgetDraft($mailbox, $row['idempotency_key'], $row['token'], $row['status']);
                } catch (Throwable $failure) {
                    $run->unreadable();
                    $this->logger?->notice('Mailbox orphan draft not deleted; retried by the next purge until its row is purged.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
                }
            }
        } while (count($unread) > $known && count($rows) === self::ORPHAN_DRAFT_BATCH && ++$batches < self::MAX_ORPHAN_DRAFT_BATCHES);
        if ($held !== [] && !$run->dryRun) {
            $run->keep(MailboxPurgeRun::DRAFTS, $this->store->countOrphanDrafts($before, array_keys($held)));
        }

        return $deleted;
    }

    /**
     * Counts and logs a mailbox whose drafts this run leaves alone, because it could not be read or disconnected.
     */
    private function notRead(MailboxPurgeRun $run, MailboxId $mailbox, Throwable $failure): void
    {
        $run->fail();
        $this->logger?->warning('Mailbox orphan drafts not deleted: the mailbox could not be read; the next purge retries them.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
    }

    /**
     * Counts what a real run would do with a draft it could read (2.19.0): the draft itself only while it is one, and its
     * row in every case, because nothing is left to retry.
     */
    private function countDraft(MailboxPurgeRun $run, MailboxId $mailbox, DraftState $state): int
    {
        $drafts = $state === DraftState::Draft ? 1 : 0;
        $run->count($mailbox->value, MailboxPurgeRun::DRAFTS, $drafts);
        $run->count($mailbox->value, MailboxPurgeRun::SENDS, 1);

        return $drafts;
    }

    /**
     * A `drafting` row without progress for `send.stale_claim_seconds`, or a `released` one: taken over by one caller.
     *
     * @param array{status: SendState, token: string, message_id: string|null} $row
     * @param string|null $signature the HTML signature paragraph, appended after the sanitiser
     */
    private function takeOverDraft(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, OutgoingMailboxMail $mail, array $row, ?string $signature): SentMessage
    {
        $stale = $row['status'] === SendState::Drafting ? $this->staleBefore() : null;
        $token = $this->token();
        if (!$this->store->takeOverSend($settings->id, $mail->idempotencyKey, $row['token'], $row['status'], $token, SendState::Drafting, $stale)) {
            throw new MailboxSendInProgress();
        }

        return $this->composeAny($settings, $gateway, $session, $mail, $token, $row['message_id'] !== null ? new ProviderMessageId($row['message_id']) : null, $signature);
    }

    /**
     * The draft path, or the direct path of a send-only provider (it never stores a draft id, so there is no previous
     * draft to drop).
     */
    private function composeAny(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, OutgoingMailboxMail $mail, string $token, ?ProviderMessageId $previous, ?string $signature): SentMessage
    {
        if ($gateway instanceof SendOnlyMailboxGatewayInterface) {
            return $this->composeDirect($settings, $gateway, $gateway, $session, $mail, $token, $signature);
        }

        return $this->compose($settings, $gateway, $session, $mail, $token, $previous, $signature);
    }

    /**
     * Send-only provider, for the holder of `$token` (row `drafting`): account check, the message built in memory, then
     * `sending` with its Message-ID. A failure here sent nothing (`released` or `failed`, as the draft path).
     */
    private function composeDirect(MailboxSettings $settings, MailboxGatewayInterface $gateway, SendOnlyMailboxGatewayInterface $direct, MailboxSession $session, OutgoingMailboxMail $mail, string $token, ?string $signature): SentMessage
    {
        $mailbox  = $settings->id;
        $key      = $mail->idempotencyKey;
        $tracking = null;

        try {
            if (!$this->engine->checkAccount($settings, $gateway, $session)) {
                throw new MailboxGrantFailure(GrantFailureReason::AccountMismatch, 'The token belongs to another account than the mailbox; nothing was sent.');
            }
            [$mail, $extras, $tracking] = $this->finish($settings, $mail, $signature);
            $prepared                   = $direct->prepare($session, $mail, $this->messageId($settings, $key), $extras);
            $since                      = $this->now();
            if (!$this->store->updateSend($mailbox, $key, $token, SendState::Drafting, SendState::Sending, ['internet_message_id' => $prepared->messageId])) {
                throw new MailboxSendInProgress();
            }
        } catch (Throwable $failure) {
            return $this->abandon($settings, $gateway, $session, $key, $token, null, $failure);
        }

        return $this->receipt($this->submitDirect($settings, $gateway, $direct, $session, $key, $token, $prepared, $since), $tracking);
    }

    /**
     * Send-only provider, step 5: one submit at a time, each preceded by the token, the submit window and the heartbeat
     * (as the draft path); one retry after a 401. The answer alone decides (the mailbox cannot be read).
     */
    private function submitDirect(MailboxSettings $settings, MailboxGatewayInterface $gateway, SendOnlyMailboxGatewayInterface $direct, MailboxSession $session, string $key, string $token, PreparedMessage $prepared, int $since): SentMessage
    {
        $mailbox = $settings->id;
        for ($attempt = 1;; ++$attempt) {
            $submitted = false;
            $sent      = null;

            try {
                $session->token();
                // Past the window nothing is handed over (a 401 before it took nothing either).
                if ($this->now() - $since <= intdiv($this->options->staleClaimSeconds, 2)) {
                    if (!$this->store->updateSend($mailbox, $key, $token, SendState::Sending, SendState::Sending)) {
                        // Another worker took the key over (stale): it settles it as unknown; nothing is submitted here.
                        throw new MailboxSendInProgress(true);
                    }
                    $submitted = true;
                    $sent      = $direct->submit($session, $prepared);
                }
            } catch (MailboxSendInProgress $stop) {
                throw $stop;
            } catch (SubmitTokenRejected) {
                if ($attempt === 1) {
                    // Audit ZBU-L2: the refreshed token must still be the mailbox's account before the one retry (another
                    // account's Gmail would send it from its own address).
                    try {
                        $same = $this->engine->checkAccount($settings, $gateway, $session);
                    } catch (Throwable $failure) {
                        return $this->afterDirectFailure($settings, $key, $token, $failure, false);
                    }
                    if ($same) {
                        continue;
                    }

                    return $this->releaseDirect($settings, $key, $token, new MailboxGrantFailure(GrantFailureReason::AccountMismatch, 'The refreshed token belongs to another account than the mailbox; nothing was sent.'));
                }

                return $this->releaseDirect($settings, $key, $token, new MailboxGrantFailure(GrantFailureReason::Revoked, 'The provider refused a fresh token of the submit (HTTP 401); nothing was sent.'));
            } catch (Throwable $failure) {
                return $this->afterDirectFailure($settings, $key, $token, $failure, $submitted);
            }
            if (!$sent instanceof SubmittedMessage) {
                return $this->releaseDirect($settings, $key, $token, new MailboxProviderFailure('The submit window passed before the message was handed to the provider (slow token refresh); nothing was sent.', MailboxProviderFailure::TRANSIENT));
            }

            try {
                $recorded = $this->store->updateSend($mailbox, $key, $token, SendState::Sending, SendState::Sent, ['provider_message_id' => $sent->id->value, 'thread_id' => $sent->threadId, 'sent_at' => $this->now()]);
            } catch (Throwable $storage) {
                // Audit ZBU-I5: Gmail sent it but the row could not be written. The row stays `sending` (settled
                // `unknown` once stale, never resent); the caller must not send it again with a new key.
                $this->logger?->warning('Mailbox send: the message was sent but its row could not be recorded; the key ends unknown and is never sent again.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $storage::class]);

                throw new MailboxSendOutcomeUnknown();
            }
            if (!$recorded) {
                return $this->lostOutcome($mailbox, $key, $settings->provider);
            }
            $this->logger?->info('Mailbox message sent.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);
            $row = $this->store->sendRow($mailbox, $key);

            return $this->sentMessage($row ?? ['message_id' => $sent->id->value, 'internet_message_id' => $prepared->messageId, 'thread_id' => $sent->threadId, 'sent_at' => $this->now()], false, $settings->provider);
        }
    }

    /**
     * A failed submit of a send-only provider: a definite 4xx answer (or a failure before the request) sent nothing:
     * `released` for a grant, token or rate-limit failure (429 included), `failed` for another refusal. Anything else is
     * `unknown`, also 408 and 425, which prove nothing about the message, and an answer that could not be read.
     *
     * @throws Throwable
     */
    private function afterDirectFailure(MailboxSettings $settings, string $key, string $token, Throwable $failure, bool $submitted): SentMessage
    {
        $answered = $failure instanceof MailboxProviderFailure && $failure->status !== null && $failure->status >= 400 && ($failure->status === 429 || !GraphException::isTransientStatus($failure->status));
        if ($submitted && !$answered && !$failure instanceof MailboxGrantFailure) {
            if (!$this->store->updateSend($settings->id, $key, $token, SendState::Sending, SendState::Unknown, ['reason' => 'submit_unconfirmed'])) {
                return $this->lostOutcome($settings->id, $key, $settings->provider);
            }
            $this->logger?->warning('Mailbox send outcome unknown: the provider gave no definite answer and the mailbox cannot be read; it is never sent again.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $settings->id->value, 'error' => $failure::class]);

            throw new MailboxSendOutcomeUnknown();
        }
        if ($failure instanceof MailboxProviderFailure && !$failure->isRetryable()) {
            $reason = $this->reason($failure);
            if (!$this->store->updateSend($settings->id, $key, $token, SendState::Sending, SendState::Failed, ['reason' => $reason])) {
                return $this->lostOutcome($settings->id, $key, $settings->provider);
            }
            $this->logger?->notice('Mailbox send refused by the provider; nothing was sent.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $settings->id->value, 'status' => $failure->status]);

            $this->forgetTracking($settings->id, $key);

            throw new MailboxSendFailed($reason);
        }

        return $this->releaseDirect($settings, $key, $token, $failure);
    }

    /**
     * `sending` → `released` for a send-only provider that sent nothing (the next call with the key sends); a grant
     * failure pauses the mailbox first.
     *
     * @throws Throwable the failure
     */
    private function releaseDirect(MailboxSettings $settings, string $key, string $token, Throwable $failure): SentMessage
    {
        if ($failure instanceof MailboxGrantFailure) {
            $this->engine->grantFailed($settings->id, $settings->provider, $failure->reason);
        }

        $released = true;

        try {
            $released = $this->store->updateSend($settings->id, $key, $token, SendState::Sending, SendState::Released);
        } catch (Throwable $storage) {
            // The claim goes stale and is settled as unknown: never sent twice.
            $this->logger?->warning('Mailbox send: the released claim could not be recorded; it is settled once stale.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $settings->id->value, 'error' => $storage::class]);
        }
        if (!$released) {
            return $this->lostOutcome($settings->id, $key, $settings->provider);
        }
        $this->logger?->notice('Mailbox send stopped before the provider took it; nothing was sent.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $settings->id->value, 'error' => $failure::class]);

        throw $failure;
    }

    /**
     * A `sending` row of a send-only provider seen by another call: in flight while fresh; once stale (its holder
     * stopped without an answer, e.g. a crash), taken over by one caller and settled `unknown`: the mailbox cannot be
     * read, so it is never sent again.
     *
     * @param array{token: string, updated_at: int} $row
     *
     * @throws MailboxSendInProgress
     * @throws MailboxSendOutcomeUnknown
     */
    private function settleDirect(MailboxSettings $settings, string $key, array $row): SentMessage
    {
        $stale = $this->staleBefore();
        $token = $this->token();
        if ($row['updated_at'] >= $stale || !$this->store->takeOverSend($settings->id, $key, $row['token'], SendState::Sending, $token, SendState::Sending, $stale)) {
            throw new MailboxSendInProgress(true);
        }
        if (!$this->store->updateSend($settings->id, $key, $token, SendState::Sending, SendState::Unknown, ['reason' => 'submit_interrupted'])) {
            return $this->lostOutcome($settings->id, $key, $settings->provider);
        }
        $this->logger?->warning('Mailbox send outcome unknown: an interrupted submit cannot be checked (send-only mailbox); it is never sent again.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $settings->id->value]);

        throw new MailboxSendOutcomeUnknown();
    }

    /**
     * Steps 2 – 5 for the holder of `$token` (row `drafting`).
     *
     * @param ProviderMessageId|null $previous the draft of an abandoned attempt (never submitted): deleted first
     * @param string|null $signature the HTML signature paragraph, appended after the sanitiser
     */
    private function compose(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, OutgoingMailboxMail $mail, string $token, ?ProviderMessageId $previous, ?string $signature): SentMessage
    {
        $mailbox  = $settings->id;
        $key      = $mail->idempotencyKey;
        $draft    = null;
        $since    = 0;
        $tracking = null;

        try {
            if (!$this->engine->checkAccount($settings, $gateway, $session)) {
                throw new MailboxGrantFailure(GrantFailureReason::AccountMismatch, 'The token belongs to another account than the mailbox; nothing was sent.');
            }
            if ($previous instanceof ProviderMessageId) {
                $this->dropPrevious($settings, $gateway, $session, $key, $token, $previous);
            }
            [$mail, $extras, $tracking] = $this->finish($settings, $mail, $signature);
            $draft                      = $gateway->createDraft($session, $mail, $this->messageId($settings, $key), $extras);
            if (!$this->store->updateSend($mailbox, $key, $token, SendState::Drafting, SendState::Drafting, ['provider_message_id' => $draft->id->value, 'internet_message_id' => $draft->internetMessageId !== '' ? $draft->internetMessageId : null, 'thread_id' => $draft->threadId])) {
                throw new MailboxSendInProgress();
            }
            $gateway->updateDraft($session, $draft, $mail, $extras);
            foreach ($mail->attachments as $attachment) {
                // @igor-ignore - The closure runs synchronously inside addAttachment(); it is not stored on the service.
                $gateway->addAttachment($session, $draft, $attachment, function () use ($mailbox, $key, $token): void {
                    if (!$this->store->updateSend($mailbox, $key, $token, SendState::Drafting, SendState::Drafting)) {
                        throw new MailboxSendInProgress();
                    }
                });
            }
            $since = $this->now();
            if (!$this->store->updateSend($mailbox, $key, $token, SendState::Drafting, SendState::Sending)) {
                throw new MailboxSendInProgress();
            }
        } catch (Throwable $failure) {
            return $this->abandon($settings, $gateway, $session, $key, $token, $draft?->id, $failure);
        }

        return $this->receipt($this->submit($settings, $gateway, $session, $key, $token, $draft->id, $since, false), $tracking);
    }

    /**
     * The result of this call's submit with the tracking send id of the body it sent (audit ZFX-L1); a replay (the key
     * was settled by another holder) is answered as it is.
     */
    private function receipt(SentMessage $sent, ?string $tracking): SentMessage
    {
        if ($sent->replayed || $tracking === null) {
            return $sent;
        }

        return new SentMessage($sent->id, $sent->internetMessageId, $sent->providerThreadId, $sent->threadKey, $sent->sentAt, false, $sent->idempotencyKey, $tracking);
    }

    /**
     * Deletes the draft an abandoned attempt left (it never reached `sending`, so MailKit never submitted it). A draft
     * that reads as sent was sent from the mailbox by hand: the key is `unknown` and nothing is sent again.
     *
     * @throws MailboxSendOutcomeUnknown
     * @throws MailboxProviderFailure transient: its state cannot be read now
     */
    private function dropPrevious(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, string $key, string $token, ProviderMessageId $previous): void
    {
        $state = $gateway->draftState($session, $previous);
        if ($state === DraftState::Sent) {
            if (!$this->store->updateSend($settings->id, $key, $token, SendState::Drafting, SendState::Unknown, ['reason' => 'draft_sent_elsewhere'])) {
                throw new MailboxSendInProgress();
            }
            $this->logger?->warning('Mailbox send: the draft of an abandoned attempt was sent outside MailKit; the key is unknown and nothing is sent again.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $settings->id->value]);

            throw new MailboxSendOutcomeUnknown();
        }
        if ($state === DraftState::Unreadable) {
            throw new MailboxProviderFailure('The state of the previous draft cannot be read now.', MailboxProviderFailure::TRANSIENT);
        }
        if ($state === DraftState::Draft) {
            $gateway->deleteDraft($session, $previous);
        }
    }

    /**
     * Ends a failed attempt before the submit: deletes its draft (read as a draft first), then `failed` for a definite
     * refusal, `released` otherwise. When the key changed hands meanwhile (audit ZAV-F2), the new holder's outcome is
     * answered instead (a replay when it sent the message); otherwise it throws.
     *
     * @throws Throwable
     */
    private function abandon(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, string $key, string $token, ?ProviderMessageId $draft, Throwable $failure): SentMessage
    {
        $mailbox   = $settings->id;
        $discarded = !$draft instanceof ProviderMessageId || $this->discard($gateway, $session, $draft);
        if ($failure instanceof MailboxSendInProgress || $failure instanceof MailboxSendOutcomeUnknown) {
            throw $failure;
        }
        if ($failure instanceof MailboxGrantFailure) {
            $this->engine->grantFailed($mailbox, $settings->provider, $failure->reason);
        }
        $definite = $failure instanceof MailboxProviderFailure && !$failure->isRetryable();
        $reason   = $failure instanceof MailboxProviderFailure ? $this->reason($failure) : null;
        // The row keeps a draft id only while that draft may still exist (the next holder deletes it first).
        $set = ($draft instanceof ProviderMessageId ? ['provider_message_id' => $discarded ? null : $draft->value] : []) + ($definite ? ['reason' => $reason] : []);

        try {
            if (!$this->store->updateSend($mailbox, $key, $token, SendState::Drafting, $definite ? SendState::Failed : SendState::Released, $set)) {
                // Audit ZAV-F2: the key changed hands while this call drafted (it stalled past the stale delay); the new
                // holder may have sent the message, so its outcome is answered, not this call's failure.
                return $this->lostOutcome($mailbox, $key);
            }
        } catch (Throwable $storage) {
            // The claim then goes stale and is taken over: the original failure is what the caller needs.
            $this->logger?->warning('Mailbox send: the abandoned claim could not be recorded; it is taken over once stale.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $storage::class]);
        }
        $this->logger?->notice('Mailbox send stopped before the submit; nothing was sent.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'definite' => $definite, 'error' => $failure::class]);
        if ($definite) {
            // Audit ZFX-L1: the key is never sent, so its tracking row would never be opened.
            $this->forgetTracking($mailbox, $key);

            throw new MailboxSendFailed((string) $reason);
        }

        throw $failure;
    }

    /**
     * Step 5 for the holder of a `sending` row (audit ZAV-L1). Every submit request, the retry after a 401 included, is
     * preceded by: the token (a host refresh may take long, so it comes first), the submit window (no submit later than
     * `send.stale_claim_seconds / 2` after `sending` was written or taken over, so a request is over long before another
     * worker may read the draft state) and a conditional heartbeat on the claim token (a lost claim submits nothing).
     *
     * @param int $since UNIX seconds when this holder wrote or took over `sending`
     * @param bool $replayed this call takes over an earlier submit (the result is reported as a replay when sent)
     */
    private function submit(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, string $key, string $token, ProviderMessageId $draft, int $since, bool $replayed): SentMessage
    {
        $mailbox = $settings->id;
        for ($attempt = 1;; ++$attempt) {
            try {
                $session->token();
                if ($this->now() - $since > intdiv($this->options->staleClaimSeconds, 2)) {
                    $this->logger?->notice('Mailbox send: the submit window passed (slow token refresh); reconciled by the draft state later.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);
                    $this->pending($mailbox, $key);
                }
                if (!$this->store->updateSend($mailbox, $key, $token, SendState::Sending, SendState::Sending)) {
                    // Another worker took the key over: it decides by the draft state; nothing is submitted here.
                    throw new MailboxSendInProgress(true);
                }
                $gateway->sendDraft($session, $draft);
            } catch (MailboxSendInProgress $stop) {
                throw $stop;
            } catch (SubmitTokenRejected) {
                if ($attempt === 1) {
                    // Graph took nothing; the token was dropped. The fresh token must still be the mailbox's account
                    // (audit ZBU-L2), then window and heartbeat again.
                    try {
                        $same = $this->engine->checkAccount($settings, $gateway, $session);
                    } catch (Throwable $failure) {
                        return $this->afterFailedSubmit($settings, $gateway, $session, $key, $token, $draft, $failure, $replayed);
                    }
                    if ($same) {
                        continue;
                    }

                    return $this->afterFailedSubmit($settings, $gateway, $session, $key, $token, $draft, new MailboxGrantFailure(GrantFailureReason::AccountMismatch, 'The refreshed token belongs to another account than the mailbox; nothing was sent.'), $replayed);
                }

                return $this->afterFailedSubmit($settings, $gateway, $session, $key, $token, $draft, new MailboxGrantFailure(GrantFailureReason::Revoked, 'Microsoft Graph refused a fresh token of the submit (HTTP 401).'), $replayed);
            } catch (Throwable $failure) {
                return $this->afterFailedSubmit($settings, $gateway, $session, $key, $token, $draft, $failure, $replayed);
            }

            return $this->markSent($mailbox, $key, $token, $draft, $replayed);
        }
    }

    /**
     * Decides by the draft state after any failure of the submit (lesson of 1.8 audit NK-1 / 2.2.x: a failed submit
     * proves nothing by itself; never resubmit blindly).
     *
     * @throws Throwable
     */
    private function afterFailedSubmit(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, string $key, string $token, ProviderMessageId $draft, Throwable $failure, bool $replayed): SentMessage
    {
        $mailbox = $settings->id;
        if ($failure instanceof MailboxGrantFailure) {
            // The provider refused the token: it took nothing. The row stays `sending` and is reconciled after resume().
            $this->engine->grantFailed($mailbox, $settings->provider, $failure->reason);

            throw $failure;
        }

        try {
            $state = $gateway->draftState($session, $draft);
        } catch (MailboxGrantFailure $grant) {
            $this->engine->grantFailed($mailbox, $settings->provider, $grant->reason);

            throw $grant;
        } catch (Throwable) {
            $state = DraftState::Unreadable;
        }
        if ($state === DraftState::Sent) {
            $this->logger?->notice('Mailbox send: the submit failed but the message was sent.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);

            return $this->markSent($mailbox, $key, $token, $draft, $replayed);
        }
        if ($state === DraftState::Gone) {
            return $this->unknown($mailbox, $key, $token);
        }
        if ($state === DraftState::Draft && $failure instanceof MailboxProviderFailure && !$failure->isRetryable()) {
            // A definite refusal of a draft that is still a draft: nothing was sent. The transition comes first (audit
            // ZAV-F1): a holder that stalled past the stale delay may have lost the key to a worker that sent this very
            // draft, so it deletes the draft only while it still holds the key.
            $reason = $this->reason($failure);
            if (!$this->store->updateSend($mailbox, $key, $token, SendState::Sending, SendState::Failed, ['reason' => $reason])) {
                return $this->lostOutcome($mailbox, $key);
            }
            if ($this->delete($gateway, $session, $draft)) {
                $this->store->updateSend($mailbox, $key, $token, SendState::Failed, SendState::Failed, ['provider_message_id' => null]);
            }
            $this->logger?->notice('Mailbox send refused by the provider; nothing was sent.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'status' => $failure->status]);

            $this->forgetTracking($settings->id, $key);

            throw new MailboxSendFailed($reason);
        }
        // Ambiguous (timeout, 5xx, 429) or unreadable: the provider may still deliver it. Reconcile later by the state.
        $this->logger?->notice('Mailbox send outcome pending; reconciled by the draft state later, never resent blindly.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
        $this->scheduleReconcile($mailbox, $key);

        throw new MailboxSendInProgress(true);
    }

    /**
     * Step 6: takes a stale `sending` row over and decides by the draft state.
     *
     * @param array{token: string, message_id: string|null, attempts: int, updated_at: int} $row
     */
    private function reconcileRow(MailboxSettings $settings, MailboxGatewayInterface $gateway, MailboxSession $session, string $key, array $row): SentMessage
    {
        $mailbox = $settings->id;
        $stale   = $this->staleBefore();
        if ($row['updated_at'] >= $stale) {
            throw new MailboxSendInProgress(true);
        }
        $token = $this->token();
        $since = $this->now();
        if (!$this->store->takeOverSend($mailbox, $key, $row['token'], SendState::Sending, $token, SendState::Sending, $stale)) {
            throw new MailboxSendInProgress(true);
        }
        if ($row['message_id'] === null || $this->options->maxAttempts < $row['attempts'] + 1) {
            if (!$this->store->updateSend($mailbox, $key, $token, SendState::Sending, SendState::Unknown, ['reason' => 'attempts'])) {
                return $this->lostOutcome($mailbox, $key);
            }
            $this->logger?->warning('Mailbox send outcome unknown after the last reconcile attempt; it is never sent again.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);

            throw new MailboxSendOutcomeUnknown();
        }
        $draft = new ProviderMessageId($row['message_id']);

        try {
            if (!$this->engine->checkAccount($settings, $gateway, $session)) {
                throw new MailboxGrantFailure(GrantFailureReason::AccountMismatch, 'The token belongs to another account than the mailbox; nothing was sent.');
            }
            $state = $gateway->draftState($session, $draft);
        } catch (MailboxGrantFailure $failure) {
            $this->engine->grantFailed($mailbox, $settings->provider, $failure->reason);

            throw $failure;
        } catch (MailboxProviderFailure|MailboxTokenUnavailable) {
            $state = DraftState::Unreadable;
        }

        return match ($state) {
            DraftState::Sent       => $this->markSent($mailbox, $key, $token, $draft, true),
            DraftState::Draft      => $this->submit($settings, $gateway, $session, $key, $token, $draft, $since, true),
            DraftState::Gone       => $this->unknown($mailbox, $key, $token),
            DraftState::Unreadable => $this->pending($mailbox, $key),
        };
    }

    /**
     * `sending` → `sent`, then the sent copy is enqueued.
     */
    private function markSent(MailboxId $mailbox, string $key, string $token, ProviderMessageId $draft, bool $replayed): SentMessage
    {
        try {
            $recorded = $this->store->updateSend($mailbox, $key, $token, SendState::Sending, SendState::Sent, ['provider_message_id' => $draft->value, 'sent_at' => $this->now()]);
        } catch (Throwable $storage) {
            // Audit ZBU-I5: Graph sent it but the row could not be written. The row stays `sending` and the reconcile
            // finds the draft sent; the caller must retry with the same key, never with a new one.
            $this->logger?->warning('Mailbox send: the message was sent but its row could not be recorded; reconciled later.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $storage::class]);

            return $this->pending($mailbox, $key);
        }
        if (!$recorded) {
            // Taken over meanwhile (this call was slower than send.stale_claim_seconds): the holder's outcome is answered.
            return $this->lostOutcome($mailbox, $key);
        }

        try {
            $this->bus->dispatch(new DeliverSentCopy($mailbox->value, $draft->value), [new DelayStamp($this->options->sentCopyDelayMs)]);
        } catch (Throwable $failure) {
            // The message is sent; only the sink's copy waits for the sweep of Sent Items (when followed).
            $this->logger?->warning('Mailbox sent copy could not be enqueued.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
        }
        $this->logger?->info('Mailbox message sent.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);
        $row = $this->store->sendRow($mailbox, $key);

        return $this->sentMessage($row ?? ['message_id' => $draft->value, 'internet_message_id' => '', 'thread_id' => null, 'sent_at' => $this->now()], $replayed);
    }

    /**
     * `sending` → `unknown` (the submitted draft is gone), only while this call holds the key (audit ZAV-F1).
     *
     * @throws MailboxSendOutcomeUnknown
     */
    private function unknown(MailboxId $mailbox, string $key, string $token): SentMessage
    {
        if (!$this->store->updateSend($mailbox, $key, $token, SendState::Sending, SendState::Unknown, ['reason' => 'draft_gone'])) {
            return $this->lostOutcome($mailbox, $key);
        }
        $this->logger?->warning('Mailbox send outcome unknown: the submitted draft is gone; it is never sent again.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value]);

        throw new MailboxSendOutcomeUnknown();
    }

    /**
     * This call lost the key while it decided (it stalled past the stale delay): the row's holder decided instead, so its
     * outcome is answered and nothing of this call's view is written or deleted (audit ZAV-F1).
     *
     * @throws MailboxSendFailed
     * @throws MailboxSendOutcomeUnknown
     * @throws MailboxSendInProgress
     */
    private function lostOutcome(MailboxId $mailbox, string $key, MailboxProvider $provider = MailboxProvider::Graph): SentMessage
    {
        $row = $this->store->sendRow($mailbox, $key);

        return match ($row['status'] ?? null) {
            SendState::Sent    => $this->sentMessage($row, true, $provider),
            SendState::Failed  => throw new MailboxSendFailed($row['reason'] ?? MailboxProviderFailure::REFUSED),
            SendState::Unknown => throw new MailboxSendOutcomeUnknown(),
            default            => throw new MailboxSendInProgress(true),
        };
    }

    /**
     * @throws MailboxSendInProgress
     */
    private function pending(MailboxId $mailbox, string $key): never
    {
        $this->scheduleReconcile($mailbox, $key);

        throw new MailboxSendInProgress(true);
    }

    /**
     * The stored result of a sent key.
     *
     * @param array{message_id: string|null, internet_message_id: string, thread_id: string|null, sent_at: int|null} $row
     */
    private function sentMessage(array $row, bool $replayed, MailboxProvider $provider = MailboxProvider::Graph): SentMessage
    {
        if ($row['message_id'] === null) {
            throw new MailboxSendOutcomeUnknown();
        }
        $id = new ProviderMessageId($row['message_id']);

        return new SentMessage(
            $id,
            $row['internet_message_id'],
            $row['thread_id'],
            ThreadKey::for($provider, $row['thread_id'], [], null, $row['internet_message_id'], $id),
            new DateTimeImmutable('@' . ($row['sent_at'] ?? $this->now())),
            $replayed,
        );
    }

    /**
     * Deletes a draft MailKit created and never submitted, after reading it as a draft; true when it is gone.
     */
    private function discard(MailboxGatewayInterface $gateway, MailboxSession $session, ProviderMessageId $draft): bool
    {
        try {
            $state = $gateway->draftState($session, $draft);
        } catch (Throwable) {
            return false;
        }

        return $state === DraftState::Gone || ($state === DraftState::Draft && $this->delete($gateway, $session, $draft));
    }

    /**
     * Deletes a draft read as a draft; false when the delete failed (the id stays on the row).
     */
    private function delete(MailboxGatewayInterface $gateway, MailboxSession $session, ProviderMessageId $draft): bool
    {
        try {
            $gateway->deleteDraft($session, $draft);
        } catch (Throwable $failure) {
            $this->logger?->notice('Mailbox draft of an unsent message could not be deleted.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $session->mailbox->value, 'error' => $failure::class]);

            return false;
        }

        return true;
    }

    /**
     * Enqueues the background reconcile of a `sending` key once it is stale (best effort: a later send() with the key
     * reconciles too).
     */
    private function scheduleReconcile(MailboxId $mailbox, string $key): void
    {
        try {
            $this->bus->dispatch(new ReconcileMailboxSend($mailbox->value, $key), [new DelayStamp(($this->options->staleClaimSeconds + 1) * 1000)]);
        } catch (Throwable $failure) {
            $this->logger?->warning('Mailbox send reconcile could not be enqueued; the next send() with the key reconciles it.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
        }
    }

    /**
     * The host's message with the writer's signature (2.11.0): after the text (a blank line, then the signature); the
     * escaped HTML paragraph is returned apart and appended after MailKit's sanitiser output (audit ZFX-L4: never inside
     * the host's markup).
     *
     * @throws InvalidArgumentException the signature provider answered an unacceptable signature (nothing was claimed)
     *
     * @return array{0: OutgoingMailboxMail, 1: string|null} the signed message and the HTML paragraph (null without HTML
     *                                                       or signature)
     */
    private function signed(MailboxId $mailbox, OutgoingMailboxMail $mail): array
    {
        if (!$mail->onBehalfOf instanceof OnBehalfOf || !$this->signatures instanceof MailboxSignatureProviderInterface) {
            return [$mail, null];
        }
        $signature = $this->signatures->signatureFor($mailbox, $mail->onBehalfOf);
        if ($signature === null) {
            return [$mail, null];
        }
        $signature = str_replace(["\r\n", "\r"], "\n", $signature);
        if ($signature === '' || !mb_check_encoding($signature, 'UTF-8') || mb_strlen($signature) > MailboxSignatureProviderInterface::MAX_LENGTH || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $signature) === 1) {
            throw new InvalidArgumentException('The mailbox signature provider must return null or 1 to 1000 characters of UTF-8 without control characters other than line breaks.');
        }
        $paragraph = $mail->html !== null ? '<p>' . nl2br(htmlspecialchars($signature, ENT_QUOTES | ENT_HTML5, 'UTF-8'), false) . '</p>' : null;

        return [$this->rebuilt($mail, $mail->text === '' ? $signature : $mail->text . "\n\n" . $signature, $mail->html), $paragraph];
    }

    /**
     * Steps of the key's holder before the provider is called (2.11.0): records the writer; when there is a signature or
     * the message may be tracked, sanitises the HTML here and appends the signature; tracks the bodies when the host
     * policy says so (a tracked body over the configured limits, or whose links cannot be recorded, is sent untracked:
     * tracking never fails a send); names the writer header. Returns the message to send (the tracked text), what the
     * gateway adds (the final HTML, the header) or null, and the tracking send id of this body.
     *
     * @return array{0: OutgoingMailboxMail, 1: OutgoingExtras|null, 2: string|null}
     */
    private function finish(MailboxSettings $settings, OutgoingMailboxMail $mail, ?string $signature): array
    {
        $writer = $mail->onBehalfOf;
        if ($writer instanceof OnBehalfOf) {
            $this->store->recordWriter($settings->id, $mail->idempotencyKey, $writer);
        }
        $trackable = $this->tracksMailboxes() && $mail->recipientCount() === 1;
        $html      = $mail->html !== null && ($signature !== null || $trackable) ? ($this->sanitizer ?? new MailHtmlSanitizer())->sanitize($mail->html) . $signature : null;
        $tracked   = $html !== null && $trackable ? $this->track($settings->id, $mail, $html) : null;
        if ($tracked instanceof TrackedBody && (strlen($tracked->html) > $this->options->maxHtmlBytes || strlen((string) $tracked->text) > $this->options->maxTextBytes)) {
            // Audit ZFX-L5: the rewritten links and the pixel must not push the message over the limits.
            $this->logger?->notice('Mailbox send: the tracked body exceeds the send limits; it is sent untracked.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $settings->id->value]);
            $this->forgetTracking($settings->id, $mail->idempotencyKey);
            $tracked = null;
        }
        if ($tracked instanceof TrackedBody && $tracked->links !== []) {
            try {
                // Audit ZFX-M2: synced copies get their original links back from these rows.
                $this->store->recordTrackedLinks($settings->id, $mail->idempotencyKey, $tracked->sendId, $tracked->links);
            } catch (Throwable $failure) {
                $tracked = StorageConflicts::isConflict($failure) ? throw $failure : $this->untracked($settings->id, $mail->idempotencyKey, $failure);
            }
        }
        if ($tracked instanceof TrackedBody) {
            $html = $tracked->html;
            $mail = $tracked->text !== null ? $this->rebuilt($mail, $tracked->text, $mail->html) : $mail;
        }
        $header = $writer instanceof OnBehalfOf ? $this->onBehalfHeader : null;
        if ($html === null && $header === null) {
            return [$mail, null, null];
        }

        return [$mail, new OutgoingExtras($html, $header, $header !== null ? $writer?->name : null, $this->onBehalfHeaderOnReplies), $tracked?->sendId];
    }

    /**
     * The tracked links of a body could not be recorded: it is sent untracked (its row forgotten), so its sent copy
     * never credits the team's clicks to the recipient. Always null.
     */
    private function untracked(MailboxId $mailbox, string $key, Throwable $failure): null
    {
        $this->logger?->warning('Mailbox send: the tracked links could not be recorded; the message is sent untracked.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox->value, 'error' => $failure::class]);
        $this->forgetTracking($mailbox, $key);

        return null;
    }

    /**
     * True when mailbox sends may be tracked (the tracker and the host policy are configured).
     */
    private function tracksMailboxes(): bool
    {
        return $this->tracker instanceof EmailTracker && $this->trackingPolicy instanceof MailboxTrackingPolicyInterface;
    }

    /**
     * Forgets the tracking row of a key that is never sent (audit ZFX-L1).
     */
    private function forgetTracking(MailboxId $mailbox, string $key): void
    {
        if ($this->tracksMailboxes()) {
            $this->tracker?->forgetMailboxSend($this->trackingContext($mailbox, $key));
        }
    }

    /**
     * The tracked bodies of a message with exactly one recipient, when the host policy tracks it; else null.
     *
     * @param string $html the sanitised (and signed) HTML
     */
    private function track(MailboxId $mailbox, OutgoingMailboxMail $mail, string $html): ?TrackedBody
    {
        $policy  = $this->trackingPolicy;
        $tracker = $this->tracker;

        return $policy instanceof MailboxTrackingPolicyInterface && $tracker instanceof EmailTracker ? $tracker->trackHtml(
            $this->trackingContext($mailbox, $mail->idempotencyKey),
            $mail->templateId,
            static fn (): TrackingDecision => $policy->decide(new MailboxTrackingCandidate($mailbox, $mail->kind, strtolower([...$mail->to, ...$mail->cc, ...$mail->bcc][0]->email), $mail->templateId, $mail->onBehalfOf)),
            $html,
            $mail->text,
        ) : null;
    }

    /**
     * The tracking send id of a replayed key when its row exists, else null.
     */
    private function trackingSendId(MailboxId $mailbox, OutgoingMailboxMail $mail): ?string
    {
        if (!$this->tracksMailboxes() || $mail->html === null || $mail->recipientCount() !== 1) {
            return null;
        }

        return $this->tracker?->trackedSendId($this->trackingContext($mailbox, $mail->idempotencyKey));
    }

    /**
     * What the tracking send id of a key derives from: the mailbox and the key.
     */
    private function trackingContext(MailboxId $mailbox, string $key): string
    {
        return $mailbox->value . "\n" . $key;
    }

    /**
     * The same message with other bodies (validated again).
     */
    private function rebuilt(OutgoingMailboxMail $mail, string $text, ?string $html): OutgoingMailboxMail
    {
        return new OutgoingMailboxMail($mail->kind, $mail->inResponseTo, $mail->to, $mail->cc, $mail->bcc, $mail->subject, $text, $html, $mail->attachments, $mail->idempotencyKey, $mail->onBehalfOf, $mail->templateId);
    }

    /**
     * The configured `send.*` bounds.
     *
     * @param int $extraHtml bytes MailKit adds to the HTML (the signature paragraph)
     *
     * @throws InvalidArgumentException
     */
    private function checkLimits(OutgoingMailboxMail $mail, int $extraHtml = 0): void
    {
        $options = $this->options;
        if ($mail->recipientCount() > $options->maxRecipients) {
            throw new InvalidArgumentException('The message has more recipients than nowo_mail_kit.mailboxes.send.max_recipients allows.');
        }
        if (strlen($mail->text) > $options->maxTextBytes || strlen((string) $mail->html) + $extraHtml > $options->maxHtmlBytes) {
            throw new InvalidArgumentException('The message body exceeds nowo_mail_kit.mailboxes.send.max_text_bytes or max_html_bytes.');
        }
        if (count($mail->attachments) > $options->maxAttachments) {
            throw new InvalidArgumentException('The message has more attachments than nowo_mail_kit.mailboxes.send.max_attachments allows.');
        }
        foreach ($mail->attachments as $attachment) {
            if ($attachment->size > $options->maxAttachmentBytes) {
                throw new InvalidArgumentException('An attachment exceeds nowo_mail_kit.mailboxes.send.max_attachment_bytes.');
            }
        }
        if ($mail->size() > $options->maxMessageBytes) {
            throw new InvalidArgumentException('The message exceeds nowo_mail_kit.mailboxes.send.max_message_bytes.');
        }
    }

    /**
     * A rollback after the provider sent would forget the send and let a retry send again.
     *
     * @throws LogicException
     */
    private function assertOutsideTransaction(): void
    {
        if ($this->store->connection()->isTransactionActive()) {
            throw new LogicException('MailboxSenderInterface::send() must run outside a database transaction on the mailbox connection: a rollback after the provider sent would forget the send. Use a dedicated nowo_mail_kit.mailboxes.connection or call it outside the transaction.');
        }
    }

    /**
     * Message-ID of a new message: derived from the mailbox and the key (the same for every attempt of the key), on the
     * mailbox's domain.
     */
    private function messageId(MailboxSettings $settings, string $key): string
    {
        return substr(hash('sha256', $settings->id->value . "\n" . $key), 0, 32) . '.mailkit' . strrchr($settings->address, '@');
    }

    /**
     * Short reason of a refusal: the kind and the provider error code (a token of letters, digits, `.`, `_`, `-`).
     */
    private function reason(MailboxProviderFailure $failure): string
    {
        return substr($failure->reason . ($failure->providerCode !== null ? ':' . $failure->providerCode : ''), 0, 128);
    }

    private function token(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function staleBefore(): int
    {
        return $this->now() - $this->options->staleClaimSeconds;
    }

    private function now(): int
    {
        return ($this->clock ?? new NativeClock())->now()->getTimestamp();
    }
}
