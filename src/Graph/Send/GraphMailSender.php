<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Send;

use DateTimeImmutable;
use Nowo\MailKitBundle\Concurrency\DispatchFailures;
use Nowo\MailKitBundle\Graph\Event\GraphDraftCleanupUnresolvedEvent;
use Nowo\MailKitBundle\Graph\Event\GraphDraftFoundSentEvent;
use Nowo\MailKitBundle\Graph\Event\GraphUnsentDraftDeletedEvent;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeException;
use Throwable;

use function base64_encode;
use function bin2hex;
use function count;
use function fread;
use function is_bool;
use function is_string;
use function max;
use function min;
use function random_bytes;
use function rawurlencode;
use function sprintf;
use function strlen;
use function strrchr;

/**
 * Sends an e-mail from a shared mailbox through Microsoft Graph with app-only credentials (1.8).
 *
 * Flow (every call to the mailbox's `/users/{address}`; ids requested as immutable ids):
 * 1. The headers and bodies are rendered as MIME with the own `Message-ID`, `In-Reply-To`, `References` and
 *    `Reply-To`, and a draft is created from it (`POST /messages`, `text/plain` base64 MIME). Graph's JSON
 *    `internetMessageHeaders` only accepts custom `x-` headers, so the MIME path is the one that keeps the RFC 5322
 *    threading headers. The MIME part is capped ({@see MAX_MIME_BYTES}) to stay under Graph's 4 MB request limit.
 * 2. Bcc recipients are set on the draft (`PATCH bccRecipients`): MIME never carries Bcc.
 * 3. Each attachment is added below {@see LARGE_ATTACHMENT_BYTES} with one `POST /attachments`, from there with an
 *    upload session (`createUploadSession`, then `PUT` chunks of {@see CHUNK_BYTES} read from the stream, no token,
 *    only to the allowed upload hosts).
 * 4. The draft is sent (`POST /messages/{id}/send`; Exchange saves it in Sent Items with the same immutable id).
 * A failure before the send call, or a definite refusal of it, deletes the draft (best effort); an ambiguous send
 * failure checks `isDraft` first and never deletes a sent message (audit NK-1). The result carries the Graph id, the internetMessageId and
 * the conversation id.
 *
 * 2.19.0, with a clean-up bus: one draft gives at most one permission to send again. Either the failure is retryable (the
 * draft was read as a draft and is deleted, and no clean-up follows), or it is `ambiguous` and the clean-up decides later:
 * {@see GraphUnsentDraftDeletedEvent} (send again), {@see GraphDraftFoundSentEvent} (sent) or
 * {@see GraphDraftCleanupUnresolvedEvent} (a person decides). Every GraphException after the draft exists carries its id
 * ({@see GraphException::$graphId}), the same as in the event; another failure while the draft is filled (a closed attachment
 * stream) passes as it is, and the draft is deleted.
 *
 * Stateless (FrankenPHP worker mode): the mailbox and token are resolved per call. Logs carry the profile, the
 * operation, statuses and counts — never addresses, subjects, bodies, file names, tokens or the secret.
 */
final class GraphMailSender
{
    /** Attachments of this size or more go through an upload session (Graph: "3 MB" to 150 MB; 2.9 MB keeps a plain POST's base64 JSON under Graph's 4 MB request limit, audit NK-2). */
    public const LARGE_ATTACHMENT_BYTES = 2_900_000;

    /** Bytes of one upload chunk: 12 × 320 KiB (Graph recommends at most 4 MB per PUT). */
    public const CHUNK_BYTES = 3_932_160;

    /** Largest MIME draft (headers + bodies), so its base64 request stays under 4 MB. */
    public const MAX_MIME_BYTES = 2_900_000;

    /** Longest `Retry-After` the clean-up waits for, in seconds (the maximum of `graph.draft_cleanup.delay_ms`). */
    private const MAX_RETRY_AFTER = 600;

    /**
     * @param GraphMailboxProviderInterface $mailboxes mailbox port (configured profiles or the host's)
     * @param GraphApiClient $api Graph client
     * @param GraphSendLimits $limits limits checked before any call
     * @param MessageBusInterface|null $cleanupBus receives a delayed {@see DeleteGraphDraft} after an ambiguous send
     *                                             (1.9, `graph.draft_cleanup.bus`; 2.19.0: also when its state could
     *                                             not be read)
     * @param int $cleanupDelayMs delay of that message, in milliseconds (longer when Graph asks for it)
     * @param EventDispatcherInterface|null $dispatcher receives the outcomes of the clean-up (2.19.0)
     * @param ClockInterface|null $clock time of those events (2.19.0)
     */
    public function __construct(
        private readonly GraphMailboxProviderInterface $mailboxes,
        private readonly GraphApiClient $api,
        private readonly GraphSendLimits $limits = new GraphSendLimits(),
        private readonly ?LoggerInterface $logger = null,
        private readonly ?MessageBusInterface $cleanupBus = null,
        private readonly int $cleanupDelayMs = 5000,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Sends the e-mail from the profile's mailbox (null = the provider's default profile).
     *
     * @throws GraphException with the id of the draft in `graphId` once it exists (2.19.0)
     */
    public function send(GraphOutgoingMail $mail, ?string $profile = null): GraphSendResult
    {
        $mailbox = $this->mailboxes->mailbox($profile ?? $this->mailboxes->defaultProfile());
        $this->checkLimits($mail);
        $mime  = $this->mime($mail, $mailbox);
        $user  = GraphApiClient::userPath($mailbox);
        $draft = $this->api->call($mailbox, 'POST', $user . '/messages', [
            'headers' => ['Content-Type' => 'text/plain', 'Prefer' => 'IdType="ImmutableId"'],
            'body'    => base64_encode($mime['mime']),
        ], [201], 'create draft');
        $id = $draft['id'] ?? null;
        if (!is_string($id) || $id === '' || strlen($id) > 512) {
            throw new GraphException('Microsoft Graph create draft returned no message id.', GraphException::REASON_API, 201);
        }

        try {
            $this->submit($mailbox, $mail, $id, $user . '/messages/' . rawurlencode($id));
        } catch (GraphException $exception) {
            throw $exception->withGraphId($id);
        }

        $internetId = is_string($draft['internetMessageId'] ?? null) && $draft['internetMessageId'] !== '' ? $draft['internetMessageId'] : '<' . $mime['messageId'] . '>';
        if ($internetId !== '<' . $mime['messageId'] . '>') {
            $this->logger?->notice('Microsoft Graph replaced the Message-ID of a draft; the reported internetMessageId is returned.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile]);
        }
        $this->logger?->info('E-mail sent through Microsoft Graph.', [
            'bundle'      => 'NowoMailKitBundle',
            'profile'     => $mailbox->profile,
            'attachments' => count($mail->attachments),
        ]);

        return new GraphSendResult($id, $internetId, is_string($draft['conversationId'] ?? null) ? $draft['conversationId'] : null, $mailbox->profile);
    }

    /**
     * Fills the draft and sends it. Returns when it was sent; every failure leaves this method as an exception.
     *
     * @param string $id Graph id of the draft
     *
     * @throws GraphException
     */
    private function submit(GraphMailbox $mailbox, GraphOutgoingMail $mail, string $id, string $messagePath): void
    {
        try {
            if ($mail->bcc !== []) {
                $this->api->call($mailbox, 'PATCH', $messagePath, [
                    'headers' => ['Prefer' => 'IdType="ImmutableId"'],
                    'json'    => ['bccRecipients' => $this->recipientsJson($mail->bcc)],
                ], [200], 'set bcc');
            }
            foreach ($mail->attachments as $attachment) {
                $this->attach($mailbox, $messagePath, $attachment);
            }
        } catch (Throwable $exception) {
            // Before the send call: the message is certainly still a draft.
            $this->discardDraft($mailbox, $messagePath);

            throw $exception;
        }

        try {
            $this->api->call($mailbox, 'POST', $messagePath . '/send', [
                'headers' => ['Prefer' => 'IdType="ImmutableId"'],
                'body'    => '',
            ], [202], 'send');
        } catch (GraphException $exception) {
            if ($this->refused($exception)) {
                // A definite refusal (4xx, no attempt before it): nothing was sent.
                $this->discardDraft($mailbox, $messagePath);

                throw $exception;
            }
            // Timeout, network error, 5xx, 429 / 503, any failure after a repeat by the HTTP client: Exchange may have sent
            // it. With immutable ids the sent copy keeps the draft's id, so deleting it blindly would move a sent message to
            // Deleted Items (audit NK-1).
            $state = $this->draftState($mailbox, $messagePath);
            if ($state !== GraphDraftState::Sent && $this->cleanupBus instanceof MessageBusInterface) {
                if ($state === GraphDraftState::Draft && $this->refusedByThrottling($exception) && $this->deleteRefusedDraft($mailbox, $messagePath)) {
                    // 2.19.0: refused, read as a draft and deleted: the caller may send again. No clean-up is scheduled, so
                    // this draft gives no second permission.
                    throw $exception;
                }
                // Exchange may still be processing a send it accepted (audit NQ-L5 / NQ-v L3): a delayed message reads the
                // state again and deletes only a draft; until then the outcome is unknown, so the send must not be
                // retried (a retry could duplicate a message Exchange sends after all).
                $this->scheduleCleanup($this->cleanupBus, $mailbox, $id, $mail->messageId, $exception->retryAfter);
                $this->logger?->notice('Microsoft Graph send outcome unknown; the delayed clean-up decides and the send is not retried.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'status' => $exception->status]);

                throw GraphException::ambiguous($exception);
            }
            if ($state === GraphDraftState::Draft) {
                // Without a cleanup bus: read once more at once. A send Exchange completes after this read is still
                // deleted with its draft (residual race, documented; configure graph.draft_cleanup.bus).
                $state = $this->draftState($mailbox, $messagePath);
            }
            if ($state === GraphDraftState::Draft) {
                $this->discardDraft($mailbox, $messagePath);

                throw $exception;
            }
            if ($state !== GraphDraftState::Sent) {
                $this->logger?->notice('Microsoft Graph send outcome unknown; the draft is kept and the send is not retried.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'status' => $exception->status]);

                throw GraphException::ambiguous($exception);
            }
            $this->logger?->notice('Microsoft Graph send call failed but the message was sent.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'status' => $exception->status]);
        }
    }

    private function checkLimits(GraphOutgoingMail $mail): void
    {
        if (count($mail->attachments) > $this->limits->maxAttachments) {
            throw GraphException::invalidMessage(sprintf('Too many attachments (at most %d).', $this->limits->maxAttachments));
        }
        $total = strlen((string) $mail->text) + strlen((string) $mail->html);
        foreach ($mail->attachments as $attachment) {
            if ($attachment->size > $this->limits->maxAttachmentBytes || $attachment->size > GraphSendLimits::GRAPH_MAX_ATTACHMENT_BYTES) {
                throw GraphException::invalidMessage(sprintf('An attachment exceeds the size limit (%d bytes).', $this->limits->maxAttachmentBytes));
            }
            $total += $attachment->size;
        }
        if ($total > $this->limits->maxMessageBytes) {
            throw GraphException::invalidMessage(sprintf('The e-mail exceeds the size limit (%d bytes).', $this->limits->maxMessageBytes));
        }
    }

    /**
     * @return array{mime: string, messageId: string}
     */
    private function mime(GraphOutgoingMail $mail, GraphMailbox $mailbox): array
    {
        $messageId = $mail->messageId ?? bin2hex(random_bytes(16)) . strrchr($mailbox->address, '@');

        try {
            $email = (new Email())->from(new Address($mailbox->address, $mail->fromName ?? ''))->subject($mail->subject);
            foreach ($mail->to as $recipient) {
                $email->addTo($this->address($recipient));
            }
            foreach ($mail->cc as $recipient) {
                $email->addCc($this->address($recipient));
            }
            foreach ($mail->replyTo as $recipient) {
                $email->addReplyTo($this->address($recipient));
            }
            if ($mail->text !== null) {
                $email->text($mail->text);
            }
            if ($mail->html !== null) {
                $email->html($mail->html);
            }
            $headers = $email->getHeaders();
            $headers->addIdHeader('Message-ID', $messageId);
            if ($mail->inReplyTo !== null) {
                $headers->addIdHeader('In-Reply-To', $mail->inReplyTo);
            }
            if ($mail->references !== []) {
                $headers->addIdHeader('References', $mail->references);
            }
            if ($mail->to === [] && $mail->cc === []) {
                // Bcc-only: Symfony Mime refuses to render a message without a To, Cc or Bcc header. Email::toString()
                // strips Bcc again, so the MIME carries no recipient; delivery relies on the PATCH of bccRecipients.
                $email->addBcc($this->address($mail->bcc[0]));
            }
            $mime = $email->toString();
        } catch (MimeException) {
            throw GraphException::invalidMessage('The e-mail could not be rendered as MIME (invalid address or message id).');
        }
        if (strlen($mime) > self::MAX_MIME_BYTES) {
            throw GraphException::invalidMessage(sprintf('The e-mail body is too large for Microsoft Graph (at most %d bytes of headers and bodies).', self::MAX_MIME_BYTES));
        }

        return ['mime' => $mime, 'messageId' => $messageId];
    }

    private function attach(GraphMailbox $mailbox, string $messagePath, GraphAttachment $attachment): void
    {
        $handle = $attachment->open();

        try {
            if ($attachment->size < self::LARGE_ATTACHMENT_BYTES) {
                $bytes = $this->read($handle, $attachment->size);
                $this->api->call($mailbox, 'POST', $messagePath . '/attachments', ['json' => [
                    '@odata.type'  => '#microsoft.graph.fileAttachment',
                    'name'         => $attachment->filename,
                    'contentType'  => $attachment->contentType,
                    'contentBytes' => base64_encode($bytes),
                    'isInline'     => $attachment->inline,
                ] + ($attachment->contentId !== null ? ['contentId' => $attachment->contentId] : [])], [201], 'add attachment');

                return;
            }

            $this->upload($mailbox, $messagePath, $attachment, $handle);
        } finally {
            $attachment->close($handle);
        }
    }

    /**
     * @param resource $handle
     */
    private function upload(GraphMailbox $mailbox, string $messagePath, GraphAttachment $attachment, mixed $handle): void
    {
        $session = $this->api->call($mailbox, 'POST', $messagePath . '/attachments/createUploadSession', ['json' => ['AttachmentItem' => [
            'attachmentType' => 'file',
            'name'           => $attachment->filename,
            'size'           => $attachment->size,
            'contentType'    => $attachment->contentType,
            'isInline'       => $attachment->inline,
        ] + ($attachment->contentId !== null ? ['contentId' => $attachment->contentId] : [])]], [201], 'create upload session');
        $url = $session['uploadUrl'] ?? null;
        if (!is_string($url)) {
            throw new GraphException('Microsoft Graph create upload session returned no upload URL.', GraphException::REASON_API, 201);
        }
        $this->api->assertUploadUrl($url);

        $status = 0;

        try {
            $offset = 0;
            while ($offset < $attachment->size) {
                $chunk  = $this->read($handle, min(self::CHUNK_BYTES, $attachment->size - $offset));
                $status = $this->api->uploadChunk($mailbox, $url, $chunk, $offset, $attachment->size);
                $offset += strlen($chunk);
                if ($status === 201 && $offset < $attachment->size) {
                    throw new GraphException('Microsoft Graph attachment upload ended before the last chunk.', GraphException::REASON_API, 201);
                }
            }
            if ($status !== 201) {
                throw new GraphException('Microsoft Graph attachment upload did not complete.', GraphException::REASON_API, $status);
            }
        } catch (GraphException $exception) {
            $this->api->cancelUpload($mailbox, $url);

            throw $exception;
        }
    }

    /**
     * Reads exactly `$length` bytes (a shorter stream is an error: the declared size was wrong).
     *
     * @param resource $handle
     */
    private function read(mixed $handle, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $part = fread($handle, max(1, $length - strlen($data)));
            if ($part === false || $part === '') {
                throw GraphException::invalidMessage('An attachment is shorter than its declared size.');
            }
            $data .= $part;
        }

        return $data;
    }

    /**
     * A failure that proves the message stayed unsent: a 4xx that is not transient, or no usable token (the send call was
     * never made). Not when the HTTP client repeated the request by itself, whatever the last answer says: an earlier attempt
     * may have been accepted, and a 4xx is then what Graph answers for a message that is no longer a draft. Not for an
     * unexpected 2xx or 3xx either. No answer, 408, 425, 429 and 5xx (of the token request too) are never a refusal.
     */
    private function refused(GraphException $exception): bool
    {
        if ($exception->clientRetries > 0 || $exception->isRetryable() || ($exception->status !== null && GraphException::isTransientStatus($exception->status))) {
            return false;
        }

        return $exception->status === null || $exception->status >= 400 || $exception->reason === GraphException::REASON_AUTHENTICATION;
    }

    /**
     * A 429 is the one transient answer that says Graph did not take the request. Not a 503 (same reason, `throttled`), and
     * not a 429 that a retrying HTTP client got after an earlier attempt: that one may have been accepted.
     */
    private function refusedByThrottling(GraphException $exception): bool
    {
        return $exception->status === 429 && $exception->clientRetries === 0;
    }

    /**
     * The state after an ambiguous send, with every failed read as {@see GraphDraftState::Unreadable}.
     */
    private function draftState(GraphMailbox $mailbox, string $messagePath): GraphDraftState
    {
        try {
            return $this->readDraft($mailbox, $messagePath)['state'];
        } catch (GraphException) {
            return GraphDraftState::Unreadable;
        }
    }

    /**
     * Reads whether the message is still a draft, in one call. {@see GraphDraftState::Sent} only for an explicit
     * `isDraft: false`; a missing message is `Gone`, never `Sent`.
     *
     * @throws GraphException when the state cannot be read (also an answer without the flag)
     *
     * @return array{state: GraphDraftState, conversationId: string|null, folderId: string|null}
     */
    private function readDraft(GraphMailbox $mailbox, string $messagePath): array
    {
        try {
            $answer = $this->api->call($mailbox, 'GET', $messagePath . '?$select=isDraft,conversationId,parentFolderId', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'read draft state');
        } catch (GraphException $exception) {
            if ($this->notFound($exception)) {
                return ['state' => GraphDraftState::Gone, 'conversationId' => null, 'folderId' => null];
            }

            throw $exception;
        }
        $isDraft = $answer['isDraft'] ?? null;
        if (!is_bool($isDraft)) {
            throw new GraphException('Microsoft Graph read draft state returned no draft flag.', GraphException::REASON_API, 200);
        }
        $conversationId = $answer['conversationId'] ?? null;
        $folderId       = $answer['parentFolderId'] ?? null;

        return [
            'state'          => $isDraft ? GraphDraftState::Draft : GraphDraftState::Sent,
            'conversationId' => is_string($conversationId) && $conversationId !== '' ? $conversationId : null,
            'folderId'       => is_string($folderId) && $folderId !== '' ? $folderId : null,
        ];
    }

    /**
     * Deletes a draft; false when it was not there any more.
     *
     * @throws GraphException
     */
    private function deleteDraft(GraphMailbox $mailbox, string $messagePath): bool
    {
        try {
            $this->api->call($mailbox, 'DELETE', $messagePath, [], [204], 'delete draft');
        } catch (GraphException $exception) {
            if ($this->notFound($exception)) {
                return false;
            }

            throw $exception;
        }

        return true;
    }

    /**
     * Deletes the draft of a refused send; false when that is not proven (it was gone, or the delete failed): the
     * clean-up decides then.
     */
    private function deleteRefusedDraft(GraphMailbox $mailbox, string $messagePath): bool
    {
        try {
            return $this->deleteDraft($mailbox, $messagePath);
        } catch (GraphException) {
            return false;
        }
    }

    /**
     * Graph's own 404 (a 404 of the token endpoint says nothing about the message).
     */
    private function notFound(GraphException $exception): bool
    {
        return $exception->status === 404 && $exception->reason === GraphException::REASON_API;
    }

    /**
     * Dispatches the delayed clean-up of a draft. A dispatch failure is logged and never thrown, and it does not make the
     * send retryable (2.19.0): the transport may have stored the message all the same (a connection lost at the commit), or
     * run it at once (a synchronous transport), and its clean-up could then give a second permission to send.
     */
    private function scheduleCleanup(MessageBusInterface $bus, GraphMailbox $mailbox, string $graphId, ?string $messageId, ?int $retryAfter): void
    {
        $delay = max($this->cleanupDelayMs, min($retryAfter ?? 0, self::MAX_RETRY_AFTER) * 1000);

        try {
            $bus->dispatch(new DeleteGraphDraft($mailbox->profile, $graphId, $messageId), [new DelayStamp($delay)]);
        } catch (Throwable $failure) {
            $ranAtOnce = DispatchFailures::find($failure, static fn (Throwable $cause): bool => $cause instanceof HandlerFailedException) instanceof Throwable;
            $this->logger?->warning($ranAtOnce
                ? 'Microsoft Graph draft clean-up ran at once and failed; the send is not retried. Route DeleteGraphDraft to an asynchronous transport.'
                : 'Microsoft Graph draft clean-up may not be scheduled; the send is not retried and no event may follow.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'error' => $failure::class]);
        }
    }

    /**
     * Deletes the message when it is still a draft (the delayed clean-up after an ambiguous send); true when deleted.
     *
     * 2.19.0: reports the outcome with one event: {@see GraphUnsentDraftDeletedEvent}, {@see GraphDraftFoundSentEvent} (an
     * explicit `isDraft: false` outside Deleted Items) or {@see GraphDraftCleanupUnresolvedEvent} (the message is not there, or
     * is in Deleted Items and MailKit does not know that it put it there). A state or a folder that cannot
     * be read and a failed delete throw, and a failing listener is not caught: swallowing any of them would lose the only
     * word about the message.
     *
     * @param string|null $messageId the Message-ID the host gave, for the event
     *
     * @throws GraphException when the state cannot be read or the delete fails
     */
    public function deleteDraftIfStillDraft(string $profile, string $graphId, ?string $messageId = null): bool
    {
        return $this->cleanUp(new DeleteGraphDraft($profile, $graphId, $messageId));
    }

    /**
     * The clean-up of one message (2.19.0): {@see deleteDraftIfStillDraft()}, with the confirmed delete recorded on the message
     * ({@see DeleteGraphDraft::$draftDeleted}). When a listener fails after it, Messenger's retry carries the record and
     * reports the same outcome again, whatever Graph answers about a deleted message.
     *
     * @internal
     *
     * @throws GraphException when the state cannot be read or the delete fails
     */
    public function cleanUp(DeleteGraphDraft $message): bool
    {
        $profile = $message->profile;
        $graphId = $message->graphId;
        // `??`: uninitialised in a message queued before 2.19.0.
        $messageId = $message->messageId ?? null;
        if ($graphId === '') {
            throw GraphException::invalidMessage('The Graph message id is empty.');
        }
        $mailbox     = $this->mailboxes->mailbox($profile);
        $messagePath = GraphApiClient::userPath($mailbox) . '/messages/' . rawurlencode($graphId);
        // The folder first: no call between "is a draft" and the delete, or a send completed meanwhile would be deleted.
        $deletedItems = $this->deletedItemsFolder($mailbox);
        $read         = $this->readDraft($mailbox, $messagePath);
        if ($read['state'] === GraphDraftState::Sent) {
            if (!$this->sentIsConfirmed($deletedItems, $read['folderId'])) {
                return $this->unresolved($message, $graphId, $messageId, GraphDraftCleanupUnresolvedEvent::REASON_SENT_UNCONFIRMED);
            }
            $this->logger?->info('Microsoft Graph draft clean-up: the message was sent; nothing deleted.', ['bundle' => 'NowoMailKitBundle', 'profile' => $profile]);
            $this->dispatcher?->dispatch(new GraphDraftFoundSentEvent($profile, $graphId, $messageId, $this->now(), $read['conversationId']));

            return false;
        }
        if (!$message->draftDeleted && $read['state'] === GraphDraftState::Draft) {
            if ($this->isInDeletedItems($deletedItems, $read['folderId'])) {
                if (!$message->deleteTried) {
                    return $this->unresolved($message, $graphId, $messageId, GraphDraftCleanupUnresolvedEvent::REASON_DRAFT_IN_DELETED_ITEMS);
                }
                // The delete of an earlier try had no usable answer, and here is the draft: that delete worked.
                $message->draftDeleted = true;
            } else {
                $message->draftDeleted = $this->deleteRecorded($mailbox, $messagePath, $message);
            }
        }
        if (!$message->draftDeleted) {
            return $this->unresolved($message, $graphId, $messageId, GraphDraftCleanupUnresolvedEvent::REASON_NOT_FOUND);
        }
        $this->logger?->notice('Microsoft Graph draft of an unsent message deleted.', ['bundle' => 'NowoMailKitBundle', 'profile' => $profile]);
        $this->dispatcher?->dispatch(new GraphUnsentDraftDeletedEvent($profile, $graphId, $messageId, $this->now()));

        return true;
    }

    /**
     * Ends a clean-up that can say neither "sent" nor "deleted by MailKit"; this run deleted nothing.
     *
     * @param non-empty-string $graphId the id of the message, checked by {@see cleanUp()}
     * @param GraphDraftCleanupUnresolvedEvent::REASON_* $reason
     *
     * @return false
     */
    private function unresolved(DeleteGraphDraft $message, string $graphId, ?string $messageId, string $reason): bool
    {
        $this->logger?->warning('Microsoft Graph draft clean-up: whether the message was sent is unknown; this run deleted nothing.', ['bundle' => 'NowoMailKitBundle', 'profile' => $message->profile, 'reason' => $reason]);
        $this->dispatcher?->dispatch(new GraphDraftCleanupUnresolvedEvent($message->profile, $graphId, $messageId, $reason, $this->now()));

        return false;
    }

    /**
     * Deletes the draft of a clean-up; a failure that does not prove the delete was refused is recorded on the message.
     *
     * @throws GraphException
     */
    private function deleteRecorded(GraphMailbox $mailbox, string $messagePath, DeleteGraphDraft $message): bool
    {
        try {
            return $this->deleteDraft($mailbox, $messagePath);
        } catch (GraphException $exception) {
            $message->deleteTried = $message->deleteTried || !$this->refused($exception);

            throw $exception;
        }
    }

    /**
     * Whether "not a draft" may be reported as sent: not for a message in Deleted Items, nor when a folder is not known.
     * What Graph answers about a deleted draft is not documented, and an e-mail must not be taken for sent when it was not.
     *
     * @throws GraphException when the folder read may work later
     */
    private function sentIsConfirmed(string|GraphException $deletedItems, ?string $folderId): bool
    {
        try {
            return !$this->isInDeletedItems($deletedItems, $folderId);
        } catch (GraphException $exception) {
            // The status as well: a 5xx of the token request has the reason `authentication`.
            if ($exception->isRetryable() || ($exception->status !== null && GraphException::isTransientStatus($exception->status))) {
                throw $exception;
            }

            return false;
        }
    }

    /**
     * Compares the folder of a message with Deleted Items (folder ids are constant). Not seen: a subfolder of Deleted Items,
     * and Recoverable Items.
     *
     * @throws GraphException when one of the two folders is not known
     */
    private function isInDeletedItems(string|GraphException $deletedItems, ?string $folderId): bool
    {
        if ($deletedItems instanceof GraphException) {
            throw $deletedItems;
        }

        return ($folderId ?? throw $this->noFolder()) === $deletedItems;
    }

    /**
     * Id of the Deleted Items folder. A failure is returned, not thrown: only the state of the message tells whether it matters.
     */
    private function deletedItemsFolder(GraphMailbox $mailbox): string|GraphException
    {
        try {
            $folderId = $this->api->call($mailbox, 'GET', GraphApiClient::userPath($mailbox) . '/mailFolders/deleteditems?$select=id', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'read deleted items folder')['id'] ?? null;
        } catch (GraphException $exception) {
            return $exception;
        }

        return is_string($folderId) && $folderId !== '' ? $folderId : $this->noFolder();
    }

    private function noFolder(): GraphException
    {
        return new GraphException('Microsoft Graph returned no folder id for the draft clean-up.', GraphException::REASON_API, 200);
    }

    private function now(): DateTimeImmutable
    {
        return ($this->clock ?? new NativeClock())->now();
    }

    private function discardDraft(GraphMailbox $mailbox, string $messagePath): void
    {
        try {
            $this->api->call($mailbox, 'DELETE', $messagePath, [], [204, 404], 'delete draft');
        } catch (GraphException) {
            $this->logger?->notice('Microsoft Graph draft of a failed send could not be deleted.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile]);
        }
    }

    private function address(GraphRecipient $recipient): Address
    {
        return new Address($recipient->address, $recipient->name ?? '');
    }

    /**
     * @param list<GraphRecipient> $recipients
     *
     * @return list<array{emailAddress: array{address: string, name?: string}}>
     */
    private function recipientsJson(array $recipients): array
    {
        $list = [];
        foreach ($recipients as $recipient) {
            $list[] = ['emailAddress' => ['address' => $recipient->address] + ($recipient->name !== null ? ['name' => $recipient->name] : [])];
        }

        return $list;
    }
}
