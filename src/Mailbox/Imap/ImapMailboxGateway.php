<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use Closure;
use DateTimeImmutable;
use Exception;
use finfo;
use Nowo\MailKitBundle\Graph\Inbound\GraphMessageNormalizer;
use Nowo\MailKitBundle\Graph\Inbound\InboundAddress;
use Nowo\MailKitBundle\Graph\Inbound\InboundFileTypes;
use Nowo\MailKitBundle\Graph\Send\AttachmentFilename;
use Nowo\MailKitBundle\Graph\Send\GraphAttachment;
use Nowo\MailKitBundle\Mailbox\Engine\AcknowledgingMailboxGatewayInterface;
use Nowo\MailKitBundle\Mailbox\Engine\ChangeItem;
use Nowo\MailKitBundle\Mailbox\Engine\ChangePage;
use Nowo\MailKitBundle\Mailbox\Engine\CursorExpired;
use Nowo\MailKitBundle\Mailbox\Engine\DraftRef;
use Nowo\MailKitBundle\Mailbox\Engine\DraftState;
use Nowo\MailKitBundle\Mailbox\Engine\FetchedMessage;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxGatewayInterface;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSession;
use Nowo\MailKitBundle\Mailbox\Engine\OutgoingExtras;
use Nowo\MailKitBundle\Mailbox\Engine\ProviderAccount;
use Nowo\MailKitBundle\Mailbox\Engine\RemoteSubscription;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectionInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapConnectorInterface;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapEndpoint;
use Nowo\MailKitBundle\Mailbox\Imap\Client\ImapFailure;
use Nowo\MailKitBundle\Mailbox\Port\MailboxImapAccountProviderInterface;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentKind;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentRef;
use Nowo\MailKitBundle\Mailbox\Value\BoundReason;
use Nowo\MailKitBundle\Mailbox\Value\FetchedAttachment;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\GrantFailureReason;
use Nowo\MailKitBundle\Mailbox\Value\MailboxAccessToken;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;
use Nowo\MailKitBundle\Mailbox\Value\MessageEnvelope;
use Nowo\MailKitBundle\Mailbox\Value\MessageOrigin;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingAttachment;
use Nowo\MailKitBundle\Mailbox\Value\OutgoingMailboxMail;
use Nowo\MailKitBundle\Mailbox\Value\ProviderAttachmentId;
use Nowo\MailKitBundle\Mailbox\Value\ProviderCall;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;
use Nowo\MailKitBundle\Mailbox\Value\SyncedMessage;
use Nowo\MailKitBundle\Mailbox\Value\ThreadKey;
use Nowo\MailKitBundle\Sender\MailAddress;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

use function array_slice;
use function assert;
use function count;
use function fclose;
use function fopen;
use function fread;
use function fwrite;
use function hrtime;
use function in_array;
use function intdiv;
use function is_resource;
use function is_string;
use function max;
use function mb_substr;
use function preg_match;
use function preg_replace;
use function rewind;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function trim;

use const DATE_ATOM;
use const FILEINFO_MIME_TYPE;

/**
 * IMAP provider of the mailbox engine (2.12.0, Beacon request MK-IMAP), **read-only**: it syncs one folder of a
 * mailbox hosted anywhere (no webhooks, no provider API) on `webklex/php-imap` (pure PHP; `ext-imap` is not needed).
 * Sending stays on the Mailer (SMTP); every send operation refuses.
 *
 * - **Account**: from the host's {@see MailboxImapAccountProviderInterface} per operation (TLS mandatory; password or
 *   XOAUTH2 with the token of the host's token provider, retried once with a fresh token after a refusal). The bound
 *   account id is server + port + user name; IMAP has no identity endpoint, so the directory's address is the account's.
 * - **Host guard**: every connection goes to the address {@see ImapHostGuard} resolved and checked, once, with the
 *   certificate verified against the host name.
 * - **One folder**: the directory follows `inbox` ({@see FolderRef::inbox()}), served by the account's `folder`.
 * - **Cursor**: `imap1:<UIDVALIDITY>:<last UID>`; the first sweep searches the window (`SINCE`), later ones the UIDs
 *   above the cursor, `page_size` per page. A changed UIDVALIDITY throws {@see CursorExpired}: the engine resyncs from
 *   the resync window and the host deduplicates on Message-ID (the provider ids change with the UIDs).
 * - **Size cap before download**: `RFC822.SIZE` first; reads are partial fetches of at most the cap plus one byte (the
 *   header section of a larger message: at most 256 KB), so a message over `limits.max_message_bytes` is never read
 *   whole and reaches the sink oversized. A MIME structure over {@see ImapMessageParser}'s bounds is handled the same.
 * - **Raw MIME**: every message within the cap reaches the sink with its source in {@see SyncedMessage::$rawMime}
 *   (the host may parse it itself), plus the usual normalised fields (sanitised HTML, attachments listed, read on
 *   demand). Reads use `EXAMINE`: reading never sets `\Seen`.
 * - **Acknowledgement**: only after the sink answered, the message is flagged `\Seen` and moved to the processed folder
 *   (created when missing). Idempotent: a message already gone is left alone.
 *
 * Nothing is logged with a body, a credential or an address; failures name the operation and a fixed kind. Stateless:
 * each operation opens its own connection and closes it (FrankenPHP worker mode).
 */
final readonly class ImapMailboxGateway implements MailboxGatewayInterface, AcknowledgingMailboxGatewayInterface, ImapConnectionProbeInterface
{
    /** Prefix of the folder cursor (versioned format). */
    public const CURSOR_PREFIX = 'imap1:';

    /** Largest header section read for an oversized message. */
    public const MAX_HEADER_BYTES = 262_144;

    /** Bytes sniffed for the attachment type. */
    private const SNIFF_BYTES = 8192;

    /**
     * @param int $maxMessageBytes `limits.max_message_bytes`: larger messages are never downloaded
     * @param int $connectTimeout seconds to open a connection (TCP and TLS)
     * @param int $readTimeout seconds of silence tolerated on every later read
     * @param int $operationTimeout seconds one operation (connect, login, commands, reads) may take in all
     * @param int $maxUidsPerRun most UIDs one listing keeps (`imap.max_uids_per_run`); the rest come in later runs
     */
    public function __construct(
        private ImapConnectorInterface $connector,
        private MailboxImapAccountProviderInterface $accounts,
        private ImapHostGuard $guard,
        private GraphMessageNormalizer $normalizer,
        private ImapMessageParser $parser = new ImapMessageParser(),
        private int $maxMessageBytes = 26_214_400,
        private int $connectTimeout = 10,
        private int $readTimeout = 30,
        private ?LoggerInterface $logger = null,
        private int $operationTimeout = 120,
        private ImapParsedMessageMemo $memo = new ImapParsedMessageMemo(),
        private int $maxUidsPerRun = ImapConnectionInterface::MAX_UIDS,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function provider(): MailboxProvider
    {
        return MailboxProvider::Imap;
    }

    /**
     * {@inheritDoc}
     *
     * Logs in (nothing else). IMAP has no identity endpoint: the account id is server + port + user name, and its
     * address is the directory's.
     */
    public function account(MailboxSession $session): ProviderAccount
    {
        $account = $this->run($session, 'account', static fn (ImapConnectionInterface $connection, ImapAccount $account): ImapAccount => $account);

        return new ProviderAccount($account->accountId(), $session->address !== null ? [$session->address] : []);
    }

    /**
     * {@inheritDoc}
     *
     * IMAP has no change notifications: the folder is swept.
     */
    public function subscribe(MailboxSession $session, FolderRef $folder, string $notificationUrl, string $clientState, int $expiresAt): RemoteSubscription
    {
        throw new MailboxProviderFailure('IMAP has no change notifications: the folder is swept.', MailboxProviderFailure::REFUSED);
    }

    /**
     * {@inheritDoc}
     *
     * There is never a subscription to renew.
     */
    public function renew(MailboxSession $session, string $subscriptionId, int $expiresAt): ?int
    {
        return null;
    }

    /**
     * {@inheritDoc}
     *
     * There is never a subscription to delete.
     */
    public function unsubscribe(MailboxSession $session, string $subscriptionId): void
    {
    }

    /**
     * {@inheritDoc}
     */
    public function changes(MailboxSession $session, FolderRef $folder, #[SensitiveParameter] ?string $cursor, int $since, int $pageSize): ChangePage
    {
        $this->assertFolder($folder);
        $position = $this->cursor($cursor);

        // At least one more than a page, so a cut answer still reports more to come.
        $limit = max($this->maxUidsPerRun, $pageSize + 1);

        return $this->run($session, 'list', static function (ImapConnectionInterface $connection, ImapAccount $account) use ($position, $since, $pageSize, $limit): ChangePage {
            $status = $connection->examine($account->folder);
            if ($position !== null && $position[0] !== $status->uidValidity) {
                throw new CursorExpired();
            }
            $uids = $position === null ? $connection->searchSince(new DateTimeImmutable('@' . $since), $limit) : $connection->searchFrom($position[1] + 1, $limit);
            $page = array_slice($uids, 0, max(1, $pageSize));
            if ($page !== []) {
                $last = max($page);
            } elseif ($position !== null) {
                $last = $position[1];
            } elseif ($status->uidNext > 0) {
                $last = $status->uidNext - 1;
            } else {
                $last = $connection->highestUid();
            }
            $items = [];
            foreach ($page as $uid) {
                $items[] = new ChangeItem(self::messageId($status->uidValidity, $uid), false);
            }

            return new ChangePage($items, self::CURSOR_PREFIX . $status->uidValidity . ':' . $last, count($uids) <= count($page));
        });
    }

    /**
     * {@inheritDoc}
     *
     * The size is read first: a message over the cap is never downloaded (only its header section, when small).
     */
    public function fetch(MailboxSession $session, FolderRef $folder, ProviderMessageId $message): ?FetchedMessage
    {
        $this->assertFolder($folder);
        $position = $this->position($message->value);
        if ($position === null) {
            return null;
        }
        [$validity, $uid] = $position;
        $parser           = $this->parser;
        $max              = $this->maxMessageBytes;

        /** @var array{raw: string|null, size: int, parsed: ImapParsedMessage, boundReason: BoundReason|null}|null $read */
        $read = $this->run($session, 'get_message', static function (ImapConnectionInterface $connection, ImapAccount $account) use ($validity, $uid, $parser, $max): ?array {
            if ($connection->examine($account->folder)->uidValidity !== $validity) {
                return null;
            }
            $size = $connection->sizes([$uid])[$uid] ?? null;
            if ($size === null) {
                return null;
            }
            if ($size <= $max) {
                // A partial fetch: never more than one byte over the cap, whatever the size answered.
                $raw = $connection->fetchRaw($uid, $max + 1);
                if ($raw === null) {
                    return null;
                }
                if (strlen($raw) <= $max) {
                    $parsed = $parser->parse($raw);

                    // A MIME structure over the parser's bounds is handled like an oversized message.
                    return ['raw' => $parsed->bounded ? $raw : null, 'size' => strlen($raw), 'parsed' => $parsed, 'boundReason' => $parsed->bounded ? null : $parsed->boundReason];
                }

                // The server under-reported the size: only the header section is kept.
                return ['raw' => null, 'size' => strlen($raw), 'parsed' => $parser->parse($raw, false), 'boundReason' => BoundReason::SizeTooLarge];
            }
            // Over the cap: only the start of its header section is read.
            $header = $connection->fetchHeader($uid, self::MAX_HEADER_BYTES + 1);
            if ($header === null) {
                return null;
            }

            return ['raw' => null, 'size' => $size, 'parsed' => strlen($header) <= self::MAX_HEADER_BYTES ? $parser->parse($header, false) : new ImapParsedMessage([], null, null, []), 'boundReason' => BoundReason::SizeTooLarge];
        });
        if ($read === null) {
            return null;
        }
        $parsed   = $read['parsed'];
        $data     = $this->graphData($parsed);
        $envelope = new MessageEnvelope(
            $session->mailbox,
            $folder,
            $message,
            $this->mailAddress(ImapMessageParser::addresses($parsed->header('from'))[0] ?? null),
            $this->mailAddress(ImapMessageParser::addresses($parsed->header('sender'))[0] ?? null),
            GraphMessageNormalizer::listIdOf($data),
            is_string($data['subject']) ? $data['subject'] : '',
            $this->date($parsed->header('date')),
            true,
        );

        return new FetchedMessage($message, $folder, $envelope, ['raw' => $read['raw'], 'size' => $read['size'], 'parsed' => $parsed, 'boundReason' => $read['boundReason']], $read['raw'] === null);
    }

    /**
     * {@inheritDoc}
     *
     * Never called: the change pages report no removal (a message leaves the folder when it is acknowledged).
     */
    public function stillExists(MailboxSession $session, ProviderMessageId $message): bool
    {
        return false;
    }

    /**
     * {@inheritDoc}
     *
     * From the message already read (no provider call). Every part is a downloadable file.
     */
    public function attachments(MailboxSession $session, FetchedMessage $message): array
    {
        $parsed = $message->data['parsed'] ?? null;
        if ($message->oversized || !$parsed instanceof ImapParsedMessage) {
            return [];
        }
        $refs = [];
        foreach ($parsed->attachments as $index => $attachment) {
            $cid    = $attachment->contentId !== null && preg_match(GraphAttachment::CONTENT_ID_PATTERN, $attachment->contentId) === 1 ? $attachment->contentId : null;
            $refs[] = new AttachmentRef(
                new ProviderAttachmentId($message->id->value . '-' . $index),
                AttachmentKind::File,
                AttachmentFilename::neutralise($attachment->filename),
                $this->contentType($attachment->contentType),
                strlen($attachment->content),
                $attachment->inline,
                $cid,
            );
        }

        return $refs;
    }

    /**
     * {@inheritDoc}
     */
    public function normalize(MailboxSession $session, FetchedMessage $message, array $attachments, MessageOrigin $origin): SyncedMessage
    {
        $parsed = $message->data['parsed'] ?? null;
        $parsed = $parsed instanceof ImapParsedMessage ? $parsed : new ImapParsedMessage([], null, null, []);
        $raw    = $message->data['raw'] ?? null;
        $bound  = $message->data['boundReason'] ?? null;
        $data   = $this->graphData($parsed);

        $attached = false;
        foreach ($parsed->attachments as $attachment) {
            $attached = $attached || $attachment->contentType === 'message/rfc822';
        }
        $address     = $session->address ?? '';
        $normalized  = $this->normalizer->normalize($session->mailbox->value, $address, $data, [], $attached, $message->oversized);
        $from        = $this->fromInbound($normalized->from);
        $fromMailbox = $from instanceof MailAddress && $address !== '' && strtolower($from->email) === $address;
        $text        = $normalized->text;
        $date        = $this->date($parsed->header('date'));

        return new SyncedMessage(
            mailbox: $session->mailbox,
            provider: MailboxProvider::Imap,
            folder: $message->folder,
            id: $message->id,
            providerThreadId: null,
            threadKey: ThreadKey::for(MailboxProvider::Imap, null, $normalized->references, $normalized->inReplyTo, $normalized->internetMessageId, $message->id),
            internetMessageId: $normalized->internetMessageId,
            inReplyTo: $normalized->inReplyTo,
            references: $normalized->references,
            from: $from,
            sender: $this->fromInbound($normalized->sender),
            replyTo: $this->list($normalized->replyTo),
            to: $this->list($normalized->to),
            cc: $this->list($normalized->cc),
            bcc: [],
            subject: $normalized->subject,
            snippet: mb_substr(trim((string) preg_replace('/\s+/u', ' ', mb_substr($text, 0, 4 * SyncedMessage::MAX_SNIPPET))), 0, SyncedMessage::MAX_SNIPPET),
            text: $text,
            html: $normalized->html,
            remoteImagesBlocked: $normalized->html !== null ? MailHtmlSanitizer::blockedImages($normalized->html) : 0,
            receivedAt: $date,
            sentAt: $date,
            fromMailbox: $fromMailbox,
            listId: $normalized->listId,
            attachments: $attachments,
            authentication: $normalized->authentication,
            oversized: $message->oversized,
            origin: $origin,
            rawMime: is_string($raw) ? $raw : null,
            boundReason: $message->oversized && $bound instanceof BoundReason ? $bound : null,
        );
    }

    /**
     * {@inheritDoc}
     *
     * Reads the message again (size checked first) and returns the attachment part; the parsed message is reused for
     * the next attachment of the same message for a short while ({@see ImapParsedMessageMemo}).
     */
    public function open(MailboxSession $session, ProviderMessageId $message, ProviderAttachmentId $attachment, int $maxBytes): FetchedAttachment
    {
        $position = $this->position($message->value);
        if ($position === null || !str_starts_with($attachment->value, $message->value . '-') || preg_match('/-(\d{1,4})\z/', $attachment->value, $match) !== 1) {
            throw new MailboxProviderFailure('IMAP attachment id does not belong to the message.', MailboxProviderFailure::NOT_FOUND, 404);
        }
        [$validity, $uid] = $position;
        $index            = (int) $match[1];
        $parser           = $this->parser;
        $max              = $this->maxMessageBytes;
        $memo             = $this->memo;
        $mailbox          = $session->mailbox->value;

        $part = $this->run($session, 'get_attachment', static function (ImapConnectionInterface $connection, ImapAccount $account) use ($validity, $uid, $index, $parser, $max, $memo, $mailbox): ImapParsedAttachment {
            if ($connection->examine($account->folder)->uidValidity !== $validity) {
                throw new MailboxProviderFailure('IMAP message is gone.', MailboxProviderFailure::NOT_FOUND, 404);
            }
            // Several attachments of one message: fetched and parsed once (audit ZLD-v2-H-1).
            $key    = $mailbox . "\0" . $account->accountId() . "\0" . $account->folder . "\0" . $validity . "\0" . $uid;
            $parsed = $memo->get($key);
            if ($parsed instanceof ImapParsedMessage) {
                return $parsed->attachments[$index] ?? throw new MailboxProviderFailure('IMAP attachment is gone.', MailboxProviderFailure::NOT_FOUND, 404);
            }
            $size = $connection->sizes([$uid])[$uid] ?? null;
            if ($size === null) {
                throw new MailboxProviderFailure('IMAP message is gone.', MailboxProviderFailure::NOT_FOUND, 404);
            }
            $raw = $size <= $max ? $connection->fetchRaw($uid, $max + 1) : null;
            if ($raw === null || strlen($raw) > $max) {
                throw new MailboxProviderFailure('IMAP message exceeds limits.max_message_bytes; its attachments are not read.', MailboxProviderFailure::TOO_LARGE, 413);
            }
            $parsed = $parser->parse($raw);
            if (!$parsed->bounded) {
                throw new MailboxProviderFailure('IMAP message structure exceeds the MIME parser bounds; its attachments are not read.', MailboxProviderFailure::TOO_LARGE, 413);
            }
            $memo->put($key, $parsed);
            $found = $parsed->attachments[$index] ?? null;
            if (!$found instanceof ImapParsedAttachment) {
                throw new MailboxProviderFailure('IMAP attachment is gone.', MailboxProviderFailure::NOT_FOUND, 404);
            }

            return $found;
        });
        if (strlen($part->content) > $maxBytes) {
            throw new MailboxProviderFailure('IMAP attachment exceeds the requested size limit.', MailboxProviderFailure::TOO_LARGE, 413);
        }
        $stream = fopen('php://temp/maxmemory:262144', 'w+');
        assert(is_resource($stream));
        if (@fwrite($stream, $part->content) !== strlen($part->content)) {
            // No space for the temporary file: never a cut file.
            fclose($stream);
            $this->logger?->warning('IMAP attachment not written to its temporary file.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox, 'operation' => 'get_attachment']);

            throw new MailboxProviderFailure('IMAP attachment could not be written to its temporary file.', MailboxProviderFailure::TRANSIENT, operation: 'get_attachment');
        }
        rewind($stream);
        $detected = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer((string) fread($stream, self::SNIFF_BYTES));
        rewind($stream);
        $detected = $this->contentType($detected);

        return new FetchedAttachment($stream, strlen($part->content), $detected, InboundFileTypes::safeFilename(AttachmentFilename::neutralise($part->filename), $detected));
    }

    /**
     * {@inheritDoc}
     *
     * Opens the folder read-write, then `\Seen` and a move to the processed folder (created when missing). A message no
     * longer in the folder (already acknowledged by another worker) or of an older UIDVALIDITY is left alone.
     */
    public function acknowledge(MailboxSession $session, FolderRef $folder, ProviderMessageId $message): void
    {
        $position = $this->position($message->value);
        if ($position === null) {
            return;
        }
        [$validity, $uid] = $position;
        $logger           = $this->logger;
        $mailbox          = $session->mailbox->value;

        $this->run($session, 'acknowledge', static function (ImapConnectionInterface $connection, ImapAccount $account) use ($validity, $uid, $logger, $mailbox): bool {
            if ($connection->select($account->folder)->uidValidity !== $validity) {
                $logger?->notice('IMAP message not acknowledged: the folder UIDVALIDITY changed since it was read.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $mailbox]);

                return false;
            }
            if ($connection->sizes([$uid]) === []) {
                // Already moved (another worker, a retry): nothing to do.
                return false;
            }
            if (!$connection->exists($account->processedFolder)) {
                try {
                    $connection->create($account->processedFolder);
                } catch (ImapFailure $failure) {
                    // Created meanwhile by another worker?
                    if (!$connection->exists($account->processedFolder)) {
                        throw $failure;
                    }
                }
            }
            $connection->addSeen($uid);
            $connection->move($uid, $account->processedFolder);

            return true;
        });
    }

    /**
     * {@inheritDoc}
     */
    public function probe(ImapAccount $account, ?MailboxAccessToken $token = null): ImapProbeResult
    {
        $started = hrtime(true);
        if ($account->authMode === ImapAuthMode::XOAuth2 && !$token instanceof MailboxAccessToken) {
            return new ImapProbeResult(ImapProbeResult::TOKEN_MISSING, false, $this->elapsed($started));
        }

        try {
            $connection = $this->connect($account, $account->authMode === ImapAuthMode::Password ? $account->revealPassword() : (string) $token?->reveal());

            try {
                $connection->examine($account->folder);
                $processed = $connection->exists($account->processedFolder);
            } finally {
                $connection->close();
            }
        } catch (ImapFailure $failure) {
            return new ImapProbeResult($failure->kind, false, $this->elapsed($started));
        }

        return new ImapProbeResult(null, $processed, $this->elapsed($started));
    }

    /**
     * {@inheritDoc}
     */
    public function createDraft(MailboxSession $session, OutgoingMailboxMail $mail, string $messageId, ?OutgoingExtras $extras = null): DraftRef
    {
        throw $this->readOnly();
    }

    /**
     * {@inheritDoc}
     */
    public function updateDraft(MailboxSession $session, DraftRef $draft, OutgoingMailboxMail $mail, ?OutgoingExtras $extras = null): void
    {
        throw $this->readOnly();
    }

    /**
     * {@inheritDoc}
     */
    public function addAttachment(MailboxSession $session, DraftRef $draft, OutgoingAttachment $attachment, Closure $progress): void
    {
        throw $this->readOnly();
    }

    /**
     * {@inheritDoc}
     */
    public function sendDraft(MailboxSession $session, ProviderMessageId $draft): void
    {
        throw $this->readOnly();
    }

    /**
     * {@inheritDoc}
     *
     * There are no drafts: always unreadable.
     */
    public function draftState(MailboxSession $session, ProviderMessageId $draft): DraftState
    {
        return DraftState::Unreadable;
    }

    /**
     * {@inheritDoc}
     */
    public function deleteDraft(MailboxSession $session, ProviderMessageId $draft): void
    {
        throw $this->readOnly();
    }

    /**
     * The provider message id of a UID: `<UIDVALIDITY>-<UID>`.
     */
    public static function messageId(int $uidValidity, int $uid): ProviderMessageId
    {
        return new ProviderMessageId($uidValidity . '-' . $uid);
    }

    /**
     * One operation on a fresh connection, closed afterwards; an XOAUTH2 refusal is retried once with a fresh token.
     *
     * @template T
     *
     * @param string $operation one of {@see ProviderCall::OPERATIONS}
     * @param Closure(ImapConnectionInterface, ImapAccount): T $work
     *
     * @throws MailboxGrantFailure
     * @throws MailboxProviderFailure
     *
     * @return T
     */
    private function run(MailboxSession $session, string $operation, Closure $work): mixed
    {
        $account = $this->accounts->imapAccount($session->mailbox);
        for ($attempt = 1;; ++$attempt) {
            $started = hrtime(true);

            try {
                $connection = $this->connect($account, $account->authMode === ImapAuthMode::Password ? $account->revealPassword() : $session->token()->reveal());
            } catch (ImapFailure $failure) {
                $session->called($operation, $this->status($failure->kind), $this->elapsed($started), 0, null, $attempt);
                if ($failure->kind === ImapFailure::AUTH && $account->authMode === ImapAuthMode::XOAuth2 && $attempt === 1) {
                    // The host refreshes the token before the one retry.
                    $session->rejected();

                    continue;
                }

                throw $this->failure($session, $failure, $operation);
            }

            try {
                $result = $work($connection, $account);
                $session->called($operation, 200, $this->elapsed($started), 0, null, $attempt);

                return $result;
            } catch (ImapFailure $failure) {
                $session->called($operation, $this->status($failure->kind), $this->elapsed($started), 0, null, $attempt);

                throw $this->failure($session, $failure, $operation);
            } finally {
                $connection->close();
            }
        }
    }

    /**
     * A logged-in connection to the guarded address of the account's server.
     *
     * @throws ImapFailure
     */
    private function connect(ImapAccount $account, #[SensitiveParameter] string $secret): ImapConnectionInterface
    {
        $address = $this->guard->resolve($account->host);

        return $this->connector->connect(
            new ImapEndpoint($account->host, $address, $account->port, $account->encryption, $this->connectTimeout, $this->readTimeout, $this->operationTimeout, max($this->maxMessageBytes, self::MAX_HEADER_BYTES) + 1),
            $account->username,
            $secret,
            $account->authMode,
        );
    }

    /**
     * Grant failure (credentials refused: the mailbox pauses) or provider failure (transient for a connection or
     * protocol problem, refused with the kind as code for a guard or folder problem).
     */
    private function failure(MailboxSession $session, ImapFailure $failure, string $operation): MailboxGrantFailure|MailboxProviderFailure
    {
        $this->logger?->warning('IMAP operation failed.', ['bundle' => 'NowoMailKitBundle', 'mailbox' => $session->mailbox->value, 'operation' => $operation, 'reason' => $failure->kind]);
        if ($failure->kind === ImapFailure::AUTH) {
            return new MailboxGrantFailure(GrantFailureReason::Revoked, 'IMAP login refused the mailbox credentials (' . $operation . ').');
        }
        $transient = in_array($failure->kind, [ImapFailure::CONNECT, ImapFailure::PROTOCOL, ImapFailure::PARSE_UNAVAILABLE], true);

        return new MailboxProviderFailure(
            'IMAP ' . $operation . ' failed (' . $failure->kind . ').',
            $transient ? MailboxProviderFailure::TRANSIENT : MailboxProviderFailure::REFUSED,
            $this->status($failure->kind),
            null,
            $failure->kind,
            $operation,
        );
    }

    /**
     * The status reported to the call observer (HTTP-like: 0 for a transport or protocol failure).
     */
    private function status(string $kind): int
    {
        return match ($kind) {
            ImapFailure::AUTH                                           => 401,
            ImapFailure::HOST_NOT_ALLOWED                               => 403,
            ImapFailure::FOLDER_MISSING, ImapFailure::HOST_UNRESOLVABLE => 404,
            default                                                     => 0,
        };
    }

    /**
     * IMAP mailboxes follow one folder, the account's, under the key `inbox`.
     *
     * @throws MailboxProviderFailure
     */
    private function assertFolder(FolderRef $folder): void
    {
        if (!$folder->equals(FolderRef::inbox())) {
            throw new MailboxProviderFailure('IMAP mailboxes follow one folder: the directory lists "inbox" (the account\'s folder).', MailboxProviderFailure::REFUSED, null, null, 'folder_not_followed', 'list');
        }
    }

    /**
     * UIDVALIDITY and last UID of a cursor, or null without one.
     *
     * @throws CursorExpired a cursor of another format (a provider change): resync
     *
     * @return array{0: int, 1: int}|null
     */
    private function cursor(#[SensitiveParameter] ?string $cursor): ?array
    {
        if ($cursor === null) {
            return null;
        }
        if (preg_match('/^imap1:([1-9]\d{0,9}):(\d{1,10})\z/', $cursor, $match) !== 1) {
            throw new CursorExpired();
        }

        return [(int) $match[1], (int) $match[2]];
    }

    /**
     * UIDVALIDITY and UID of a provider id, or null when it is not an IMAP id.
     *
     * @return array{0: int, 1: int}|null
     */
    private function position(string $id): ?array
    {
        return preg_match('/^([1-9]\d{0,9})-([1-9]\d{0,9})\z/', $id, $match) === 1 ? [(int) $match[1], (int) $match[2]] : null;
    }

    /**
     * The parsed message as the Graph resource fields the shared normaliser reads (one body: HTML when there is one).
     *
     * @return array<string, mixed>
     */
    private function graphData(ImapParsedMessage $parsed): array
    {
        $headers = [];
        foreach ($parsed->headers as $name => $values) {
            if ($name === 'authentication-results' || str_starts_with($name, 'x-ms-exchange-organization-')) {
                // Audit ZLD-M-1: anyone can write these into a message an IMAP server stores; only an Exchange
                // mailbox read through Graph has them stamped by the server. The verdicts stay empty.
                continue;
            }
            foreach ($values as $value) {
                $headers[] = ['name' => $name, 'value' => $value];
            }
        }
        $recipients = static function (?string $value): array {
            $list = [];
            foreach (ImapMessageParser::addresses($value) as $address) {
                $list[] = ['emailAddress' => $address];
            }

            return $list;
        };
        $from   = $recipients($parsed->header('from'))[0] ?? null;
        $sender = $recipients($parsed->header('sender'))[0] ?? null;
        $date   = $this->date($parsed->header('date'));

        return [
            'subject'                => mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', ImapMessageParser::decode($parsed->header('subject') ?? ''))), 0, GraphMessageNormalizer::MAX_SUBJECT),
            'from'                   => $from,
            'sender'                 => $sender ?? $from,
            'replyTo'                => $recipients($parsed->header('reply-to')),
            'toRecipients'           => $recipients($parsed->header('to')),
            'ccRecipients'           => $recipients($parsed->header('cc')),
            'internetMessageId'      => $parsed->header('message-id') ?? '',
            'internetMessageHeaders' => $headers,
            'body'                   => $parsed->html !== null ? ['contentType' => 'html', 'content' => $parsed->html] : ['contentType' => 'text', 'content' => (string) $parsed->text],
            'receivedDateTime'       => $date?->format(DATE_ATOM),
        ];
    }

    /**
     * @param array{address: string, name: string|null}|null $address
     */
    private function mailAddress(?array $address): ?MailAddress
    {
        return $address !== null ? $this->fromInbound(new InboundAddress($address['address'], $address['name'], '')) : null;
    }

    private function fromInbound(?InboundAddress $address): ?MailAddress
    {
        return $address instanceof InboundAddress && str_contains($address->address, '@') ? new MailAddress($address->address, $address->name) : null;
    }

    /**
     * @param list<InboundAddress> $addresses
     *
     * @return list<MailAddress>
     */
    private function list(array $addresses): array
    {
        $out = [];
        foreach ($addresses as $address) {
            $mail = $this->fromInbound($address);
            if ($mail instanceof MailAddress) {
                $out[] = $mail;
            }
        }

        return $out;
    }

    private function date(?string $value): ?DateTimeImmutable
    {
        if ($value === null || $value === '' || strlen($value) > 128) {
            return null;
        }

        try {
            return new DateTimeImmutable((string) preg_replace('/\s*\([^)]*\)\s*$/', '', $value));
        } catch (Exception) {
            return null;
        }
    }

    private function contentType(string $value): string
    {
        $type = strtolower(trim($value));

        return preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]{0,63}/[a-z0-9][a-z0-9!\#$&^_.+-]{0,126}\z#', $type) === 1 ? $type : 'application/octet-stream';
    }

    private function elapsed(int|float $started): int
    {
        return intdiv((int) (hrtime(true) - $started), 1_000_000);
    }

    private function readOnly(): MailboxProviderFailure
    {
        return new MailboxProviderFailure('IMAP mailboxes are read-only in MailKit: send through the Mailer (SMTP).', MailboxProviderFailure::REFUSED);
    }
}
