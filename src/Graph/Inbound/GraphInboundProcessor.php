<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound;

use finfo;
use Nowo\MailKitBundle\Graph\GraphApiClient;
use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\GraphMailbox;
use Nowo\MailKitBundle\Graph\GraphMailboxProviderInterface;
use Nowo\MailKitBundle\Graph\Inbound\Store\GraphInboundStore;
use Nowo\MailKitBundle\Graph\Send\AttachmentFilename;
use Nowo\MailKitBundle\Graph\Send\GraphAttachment;
use Nowo\MailKitBundle\Mailbox\Graph\GraphMailboxGateway;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_column;
use function array_filter;
use function array_values;
use function assert;
use function count;
use function fclose;
use function fopen;
use function fread;
use function in_array;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_resource;
use function is_string;
use function preg_match;
use function rawurlencode;
use function rewind;
use function strtolower;
use function trim;

use const FILEINFO_MIME_TYPE;

/**
 * Processes one inbound Graph message (1.9): fetches it (capped), claims it by internetMessageId (idempotency), reads
 * its attachments into capped temporary streams (type detected by content, names neutralised, limits applied),
 * normalises it, asks the host port for a decision and records it. Temporary streams are closed when the call ends.
 * A host exception releases the claim and is rethrown (Messenger retries); a failure to store the decision after
 * the host handled the message keeps the claim (no second hand-over) and is rethrown.
 *
 * 2.15.0: the internal-sender verdict ({@see InternalSenderEvaluator}) is computed here, from the resource this
 * processor fetched with the profile's app token, and attached with {@see GraphInboundMessage::withInternalSender()}.
 *
 * Stateless (FrankenPHP worker mode); logs carry the profile, the decision and counts — never addresses, subjects,
 * bodies or file names.
 */
final class GraphInboundProcessor
{
    /** Graph message / attachment ids accepted in a path. */
    public const ID_PATTERN = '/^[A-Za-z0-9+\/=_-]{1,512}\z/';

    /** Fields read from Graph. */
    public const SELECT = 'id,internetMessageId,conversationId,subject,from,sender,replyTo,toRecipients,ccRecipients,receivedDateTime,sentDateTime,isDraft,body,hasAttachments,internetMessageHeaders';

    /** Fields read from an oversized message (no body, no headers). */
    public const SELECT_OVERSIZED = 'id,internetMessageId,conversationId,subject,from,sender,replyTo,toRecipients,ccRecipients,receivedDateTime,hasAttachments';

    /** Fields read when even the envelope of an oversized message is over its cap. */
    public const SELECT_MINIMAL = 'id,internetMessageId,conversationId,subject,from,sender,receivedDateTime';

    /**
     * Fields of the Content-ID lookup of an inline file. `contentId` belongs to the derived type `fileAttachment`, so it
     * is selected through the type cast: Graph refuses the bare name on the base type `attachment` (HTTP 400).
     */
    public const SELECT_CONTENT_ID = 'id,isInline,microsoft.graph.fileAttachment/contentId';

    /** Cap of the oversized message's envelope read. */
    private const MAX_OVERSIZED_BYTES = 262_144;

    /** Bytes of an attachment read for the content type detection. */
    private const SNIFF_BYTES = 65_536;

    /**
     * @param int $staleClaimSeconds a `processing` claim older than this is taken over (crashed worker)
     * @param InternalSenderEvaluator|null $internalSender 2.15.0: the internal-sender verdict of each message (null:
     *                                                     `graph.inbound.internal_sender` off, every message is
     *                                                     `none` / `disabled` and no extra Graph call is made)
     */
    public function __construct(
        private readonly GraphMailboxProviderInterface $mailboxes,
        private readonly GraphApiClient $api,
        private readonly GraphInboundStore $store,
        private readonly GraphInboundHandlerInterface $handler,
        private readonly GraphMessageNormalizer $normalizer,
        private readonly InboundLimits $limits = new InboundLimits(),
        private readonly int $staleClaimSeconds = 900,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?InternalSenderEvaluator $internalSender = null,
    ) {
    }

    /**
     * Processes a message; null when it is gone, a duplicate or already being processed.
     *
     * @throws GraphException
     */
    public function process(string $profile, string $graphMessageId): ?InboundDecision
    {
        if (preg_match(self::ID_PATTERN, $graphMessageId) !== 1) {
            $this->logger?->warning('Microsoft Graph inbound message id refused.', ['bundle' => 'NowoMailKitBundle', 'profile' => $profile]);

            return null;
        }
        $mailbox = $this->mailboxes->mailbox($profile);
        $path    = GraphApiClient::userPath($mailbox) . '/messages/' . rawurlencode($graphMessageId);

        $oversized = false;

        try {
            $data = $this->api->call($mailbox, 'GET', $path . '?$select=' . self::SELECT, [
                'headers' => ['Prefer' => 'outlook.body-content-type="html", IdType="ImmutableId"'],
            ], [200], 'read message', $this->limits->maxMessageBytes);
        } catch (GraphException $exception) {
            if ($exception->status === 404) {
                $this->logger?->info('Microsoft Graph inbound message gone before it was read.', ['bundle' => 'NowoMailKitBundle', 'profile' => $profile]);

                return null;
            }
            if ($exception->reason !== GraphException::REASON_TOO_LARGE) {
                throw $exception;
            }
            // Over limits.max_message_bytes (audit NQ-L6): hand the host the envelope without body or headers, flagged
            // `oversized`, without attachments, instead of failing (and retrying) forever.
            try {
                $data = $this->api->call($mailbox, 'GET', $path . '?$select=' . self::SELECT_OVERSIZED, [
                    'headers' => ['Prefer' => 'IdType="ImmutableId"'],
                ], [200], 'read message', self::MAX_OVERSIZED_BYTES);
            } catch (GraphException $envelope) {
                if ($envelope->reason !== GraphException::REASON_TOO_LARGE) {
                    throw $envelope;
                }
                // Even the envelope is huge (thousands of recipients): without the recipient lists.
                $data = $this->api->call($mailbox, 'GET', $path . '?$select=' . self::SELECT_MINIMAL, [
                    'headers' => ['Prefer' => 'IdType="ImmutableId"'],
                ], [200], 'read message', self::MAX_OVERSIZED_BYTES);
            }
            $oversized = true;
            $this->logger?->notice('Microsoft Graph inbound message over the size limit; handed over without its body.', ['bundle' => 'NowoMailKitBundle', 'profile' => $profile]);
        }

        $internetMessageId = trim(is_string($data['internetMessageId'] ?? null) ? $data['internetMessageId'] : '', '<> ');
        $key               = $internetMessageId !== '' ? $internetMessageId : 'graph:' . $graphMessageId;
        if (!$this->store->claim($profile, $key, $this->staleClaimSeconds)) {
            $this->logger?->info('Microsoft Graph inbound message already processed.', ['bundle' => 'NowoMailKitBundle', 'profile' => $profile]);

            return null;
        }

        $attachments = [];

        try {
            $attachedMessage = false;
            if (!$oversized && GraphMessageNormalizer::mayHaveAttachments($data)) {
                [$attachments, $attachedMessage] = ($data['hasAttachments'] ?? false) === true ? $this->attachments($mailbox, $path, $this->listAttachments($mailbox, $path)) : $this->inlineImages($mailbox, $path);
            }
            $message  = $this->normalizer->normalize($profile, $mailbox->address, $data, $attachments, $attachedMessage, $oversized);
            $message  = $message->withInternalSender($this->internalSender?->evaluate($mailbox, $message, $data) ?? InternalSenderResult::none(InternalSenderReason::Disabled));
            $decision = $this->handler->handle($message);
        } catch (Throwable $exception) {
            $this->releaseClaim($profile, $key);
            $this->logger?->warning('Microsoft Graph inbound message not processed; it will be retried.', ['bundle' => 'NowoMailKitBundle', 'profile' => $profile, 'error' => $exception::class]);

            throw $exception;
        } finally {
            foreach ($attachments as $attachment) {
                $attachment->release();
            }
        }

        // 1.13 (REQ-RUNTIME-003 rule 7): outside the try — the host has handled the message, so a failed write of the
        // decision must not release the claim (a retry would hand the message over twice); it stays `processing` and
        // the failure goes to Messenger, whose retry sees the claim and skips the message.
        $this->store->complete($profile, $key, $decision->action);

        $rejected = 0;
        foreach ($attachments as $attachment) {
            $rejected += $attachment->isAccepted() ? 0 : 1;
        }
        $this->logger?->info('Microsoft Graph inbound message processed.', [
            'bundle'      => 'NowoMailKitBundle',
            'profile'     => $profile,
            'decision'    => $decision->action->value,
            'attachments' => count($attachments),
            'rejected'    => $rejected,
        ]);

        return $decision;
    }

    /**
     * Releases the claim of a message the host did not handle. A failed release is logged, never hides the host's
     * failure (rethrown by the caller): the claim is then taken over after `stale_claim_seconds`.
     */
    private function releaseClaim(string $profile, string $key): void
    {
        try {
            $this->store->release($profile, $key);
        } catch (Throwable $failure) {
            $this->logger?->error('Microsoft Graph inbound claim not released; the message is taken over after the stale-claim timeout.', ['bundle' => 'NowoMailKitBundle', 'profile' => $profile, 'error' => $failure::class]);
        }
    }

    /**
     * The attachments of a message Graph reports without any but whose body refers to inline images. A definite refusal
     * never keeps the message back: a refused list hands it over without them, with a warning; a refused image is rejected
     * alone ({@see self::download()}). Transient, token, permission and mailbox failures are thrown.
     *
     * @throws GraphException
     *
     * @return array{0: list<InboundAttachment>, 1: bool}
     */
    private function inlineImages(GraphMailbox $mailbox, string $path): array
    {
        try {
            $items = $this->listAttachments($mailbox, $path);
        } catch (GraphException $exception) {
            if (!self::isDefiniteRefusal($exception) || in_array($exception->graphCode, GraphMailboxGateway::MAILBOX_NOT_FOUND_CODES, true)) {
                throw $exception;
            }
            $this->logger?->warning('Microsoft Graph refused the inline images of a message; the message is delivered without them.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'status' => $exception->status, 'code' => $exception->graphCode]);

            return [[], false];
        }

        return $this->attachments($mailbox, $path, $items, true);
    }

    /**
     * A refusal of this one request: not transient, not about the token or a permission (401, 403 with such a code).
     */
    private static function isDefiniteRefusal(GraphException $exception): bool
    {
        $permission = $exception->status === 401
            || ($exception->status === 403 && in_array($exception->graphCode, [...GraphMailboxGateway::CONSENT_CODES, ...GraphMailboxGateway::SCOPE_MISSING_CODES], true));

        return !$permission && !$exception->isRetryable() && in_array($exception->reason, [GraphException::REASON_API, GraphException::REASON_TOO_LARGE], true);
    }

    /**
     * The attachments of a message as Graph lists them now.
     *
     * @throws GraphException
     *
     * @return list<array<mixed>>
     */
    private function listAttachments(GraphMailbox $mailbox, string $path): array
    {
        $list = $this->api->call($mailbox, 'GET', $path . '/attachments?$select=id,name,contentType,size,isInline', [
            'headers' => ['Prefer' => 'IdType="ImmutableId"'],
        ], [200], 'list attachments');

        return array_values(array_filter(is_array($list['value'] ?? null) ? $list['value'] : [], is_array(...)));
    }

    /**
     * @param list<array<mixed>> $items {@see self::listAttachments()}
     * @param bool $optional a file refused for good is rejected alone instead of failing the message
     *
     * @throws GraphException
     *
     * @return array{0: list<InboundAttachment>, 1: bool} attachments and whether an e-mail was attached
     */
    private function attachments(GraphMailbox $mailbox, string $path, array $items, bool $optional = false): array
    {
        $attachments     = [];
        $attachedMessage = false;
        $total           = 0;
        $refusalLogged   = false;
        foreach ($items as $item) {
            $name     = AttachmentFilename::neutralise(is_string($item['name'] ?? null) ? $item['name'] : null);
            $declared = strtolower(trim(is_string($item['contentType'] ?? null) ? $item['contentType'] : ''));
            $declared = preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]{0,63}/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#', $declared) === 1 ? $declared : 'application/octet-stream';
            $size     = is_numeric($item['size'] ?? null) ? (int) $item['size'] : 0;
            $inline   = is_bool($item['isInline'] ?? null) && $item['isInline'];
            $type     = is_string($item['@odata.type'] ?? null) ? $item['@odata.type'] : '';
            $id       = is_string($item['id'] ?? null) ? $item['id'] : '';

            $rejection = match (true) {
                $type !== '#microsoft.graph.fileAttachment' || preg_match(self::ID_PATTERN, $id) !== 1 => InboundAttachment::REJECTED_UNSUPPORTED,
                InboundFileTypes::dangerous(InboundFileTypes::extension($name))                        => InboundAttachment::REJECTED_EXTENSION,
                count($attachments) >= $this->limits->maxAttachments                                   => InboundAttachment::REJECTED_COUNT,
                $size > $this->limits->maxAttachmentBytes                                              => InboundAttachment::REJECTED_SIZE,
                $total + $size > $this->limits->maxTotalAttachmentBytes                                => InboundAttachment::REJECTED_TOTAL_SIZE,
                default                                                                                => null,
            };
            if ($type === '#microsoft.graph.itemAttachment') {
                $attachedMessage = true;
            }
            if ($rejection !== null) {
                $attachments[] = new InboundAttachment($name, $declared, null, $size, $inline, null, null, $rejection);

                continue;
            }

            $itemPath      = $path . '/attachments/' . rawurlencode($id);
            $contentId     = $inline ? $this->contentId($mailbox, $itemPath, $refusalLogged) : null;
            $attachment    = $this->download($mailbox, $path, $id, $name, $declared, $inline, $contentId, $optional);
            $attachments[] = $attachment;
            $total += $attachment->size;
        }

        return [$attachments, $attachedMessage];
    }

    /**
     * Content-ID an inline part is referenced by (`cid:`), or null. It is optional: when Graph refuses the lookup for
     * good the message is still handed over, with one summary warning per message (`$refusalLogged`) besides the
     * client's own warning for each refused call. Transient (408, 425, 429, 5xx, network), token and permission failures
     * (401, 403 with a permission code) are thrown as for any other call.
     *
     * @throws GraphException
     */
    private function contentId(GraphMailbox $mailbox, string $path, bool &$refusalLogged): ?string
    {
        try {
            return self::contentIdOf($this->api->call($mailbox, 'GET', $path . '?$select=' . self::SELECT_CONTENT_ID, ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'read attachment', 65_536));
        } catch (GraphException $exception) {
            if (!self::isDefiniteRefusal($exception)) {
                throw $exception;
            }
            if (!$refusalLogged) {
                $refusalLogged = true;
                $this->logger?->warning('Microsoft Graph refused the Content-ID lookup of an inline attachment; the message is delivered without it.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'operation' => 'read attachment', 'status' => $exception->status, 'code' => $exception->graphCode]);
            }

            return null;
        }
    }

    /**
     * The valid Content-ID (without angle brackets) of a {@see self::SELECT_CONTENT_ID} answer, or null.
     *
     * @internal
     *
     * @param array<mixed> $meta
     */
    public static function contentIdOf(array $meta): ?string
    {
        // OData answers a cast property under its own name; the qualified name is accepted too.
        $value = $meta['contentId'] ?? $meta['microsoft.graph.fileAttachment/contentId'] ?? null;
        $cid   = is_string($value) ? trim($value, '<> ') : '';

        return preg_match(GraphAttachment::CONTENT_ID_PATTERN, $cid) === 1 ? $cid : null;
    }

    /**
     * Downloads one file. A file that is gone does not keep the message back: after an HTTP 404 the message is read again
     * with the same credentials, then the file once more. After a second 404 the attachments are listed again: still listed,
     * the file is `unavailable`; no longer listed, the 404 is thrown, so the retry starts from the new list (the file may
     * have been replaced under another id). A mailbox or permission failure also fails these reads and is thrown. Any other
     * status is thrown at once, except a definite refusal of an `$optional` file, which is rejected as `unavailable`.
     *
     * @param bool $optional a definite refusal rejects this file only
     * @param bool $confirmed the message was read again after a first 404
     *
     * @throws GraphException
     */
    private function download(GraphMailbox $mailbox, string $messagePath, string $id, string $name, string $declared, bool $inline, ?string $contentId, bool $optional, bool $confirmed = false): InboundAttachment
    {
        $stream = fopen('php://temp/maxmemory:262144', 'w+');
        assert(is_resource($stream));

        try {
            $size = $this->api->download($mailbox, $messagePath . '/attachments/' . rawurlencode($id) . '/$value', $stream, $this->limits->maxAttachmentBytes, 'read attachment');
        } catch (GraphException $exception) {
            fclose($stream);
            if ($exception->reason === GraphException::REASON_TOO_LARGE) {
                return new InboundAttachment($name, $declared, null, 0, $inline, $contentId, null, InboundAttachment::REJECTED_SIZE);
            }
            if ($exception->status !== 404 && $optional && self::isDefiniteRefusal($exception)) {
                $this->logger?->warning('Microsoft Graph refused an inline image of a message; the message is delivered with it marked unavailable.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'operation' => 'read attachment', 'status' => $exception->status, 'code' => $exception->graphCode]);

                return new InboundAttachment($name, $declared, null, 0, $inline, $contentId, null, InboundAttachment::REJECTED_UNAVAILABLE);
            }
            if ($exception->status !== 404 || in_array($exception->graphCode, GraphMailboxGateway::MAILBOX_NOT_FOUND_CODES, true)) {
                throw $exception;
            }
            if ($confirmed) {
                if (!in_array($id, array_column($this->listAttachments($mailbox, $messagePath), 'id'), true)) {
                    throw $exception;
                }
                $this->logger?->warning('Microsoft Graph no longer has an attachment of an inbound message; the message is delivered with it marked unavailable.', ['bundle' => 'NowoMailKitBundle', 'profile' => $mailbox->profile, 'operation' => 'read attachment', 'status' => $exception->status, 'code' => $exception->graphCode]);

                return new InboundAttachment($name, $declared, null, 0, $inline, $contentId, null, InboundAttachment::REJECTED_UNAVAILABLE);
            }
            if (!$this->isReadable($mailbox, $messagePath)) {
                throw $exception;
            }

            return $this->download($mailbox, $messagePath, $id, $name, $declared, $inline, $contentId, $optional, true);
        }

        rewind($stream);
        $detected = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer((string) fread($stream, self::SNIFF_BYTES));
        if (!$this->limits->allows($detected)) {
            fclose($stream);

            return new InboundAttachment($name, $declared, $detected, $size, $inline, $contentId, null, InboundAttachment::REJECTED_TYPE);
        }

        return new InboundAttachment($name, $declared, $detected, $size, $inline, $contentId, $stream, null, InboundFileTypes::safeFilename($name, $detected));
    }

    /**
     * Whether the message can still be read: the mailbox exists and the token may read its messages.
     */
    private function isReadable(GraphMailbox $mailbox, string $messagePath): bool
    {
        try {
            $data = $this->api->call($mailbox, 'GET', $messagePath . '?$select=id', ['headers' => ['Prefer' => 'IdType="ImmutableId"']], [200], 'read message', 65_536);
        } catch (GraphException) {
            return false;
        }

        return is_string($data['id'] ?? null) && $data['id'] !== '';
    }
}
