<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use DateTimeImmutable;
use Nowo\MailKitBundle\Graph\Inbound\AuthenticationResults;
use Nowo\MailKitBundle\Mailbox\Html\MailHtmlSanitizer;
use Nowo\MailKitBundle\Sender\MailAddress;

use function array_replace;
use function mb_substr;

/**
 * One message of a delegated mailbox, normalised for the host's sink (2.5.0, design section 5.3).
 *
 * Everything here comes from the sender: escape text and names on output. `$html` is already sanitised by
 * MailKit's mail HTML sanitiser (no script, event handler, form, iframe, `style` element or attribute; links `http`,
 * `https`, `mailto` only; with `html.remote_images: blocked` remote images carry their URL in
 * `data-mail-kit-remote-src` instead of `src`, counted in `$remoteImagesBlocked`; `cid:` images reference inline
 * {@see AttachmentRef}s). No attachment content: read it on demand. `$bcc` is filled for messages the mailbox sent.
 *
 * The sink stores it idempotently by (`$mailbox`, `$id`): a second delivery must answer
 * {@see StoreOutcome::Duplicate}.
 */
final readonly class SyncedMessage
{
    /** Longest snippet, in characters. */
    public const MAX_SNIPPET = 255;

    /**
     * @param string|null $providerThreadId provider thread id (Graph conversationId), or null
     * @param string $internetMessageId Message-ID without angle brackets ('' when the provider gave none)
     * @param list<string> $references References ids without angle brackets, oldest first (at most 100)
     * @param list<MailAddress> $replyTo
     * @param list<MailAddress> $to
     * @param list<MailAddress> $cc
     * @param list<MailAddress> $bcc filled only for messages the mailbox sent
     * @param string $subject subject without control characters (at most 998 characters)
     * @param string $snippet first {@see MAX_SNIPPET} characters of the text, whitespace collapsed
     * @param string $text plain text (the text body, or derived from the sanitised HTML)
     * @param string|null $html sanitised HTML, or null for a text-only message
     * @param int $remoteImagesBlocked remote images whose URL moved to `data-mail-kit-remote-src`
     * @param bool $fromMailbox the From address is the mailbox's own address. From is set by the sender and can be
     *                          spoofed: this is not authentication (use the folder, `$origin` or `$authentication`)
     * @param string|null $listId List-Id without angle brackets, or null
     * @param list<AttachmentRef> $attachments
     * @param bool $oversized over `limits.max_message_bytes`: no body, headers or attachments were read
     * @param OnBehalfOf|null $onBehalfOf 2.11.0: the writer recorded with the send, on a {@see MessageOrigin::SentCopy}
     *                                    only (null for every other message, and once the send row was purged or the
     *                                    writer erased)
     * @param string|null $rawMime 2.12.0: the RFC 5322 source of an IMAP message within `limits.max_message_bytes`
     *                             (parse it yourself if you need more than the normalised fields); null for the other
     *                             providers and for an oversized message. Untrusted, like every other field
     * @param BoundReason|null $boundReason 2.15.0: why an IMAP message arrived bounded (`$oversized` true: no body,
     *                                      attachments or raw source), from the limits the IMAP sync enforces; since
     *                                      2.15.1 also set on a Graph message over `limits.max_message_bytes`
     *                                      (always {@see BoundReason::SizeTooLarge}). Null when the message was read
     *                                      whole, and for the other providers. A fixed code, never message data
     */
    public function __construct(
        public MailboxId $mailbox,
        public MailboxProvider $provider,
        public FolderRef $folder,
        public ProviderMessageId $id,
        public ?string $providerThreadId,
        public ThreadKey $threadKey,
        public string $internetMessageId,
        public ?string $inReplyTo,
        public array $references,
        public ?MailAddress $from,
        public ?MailAddress $sender,
        public array $replyTo,
        public array $to,
        public array $cc,
        public array $bcc,
        public string $subject,
        public string $snippet,
        public string $text,
        public ?string $html,
        public int $remoteImagesBlocked,
        public ?DateTimeImmutable $receivedAt,
        public ?DateTimeImmutable $sentAt,
        public bool $fromMailbox,
        public ?string $listId,
        public array $attachments,
        public AuthenticationResults $authentication,
        public bool $oversized,
        public MessageOrigin $origin,
        public ?OnBehalfOf $onBehalfOf = null,
        public ?string $rawMime = null,
        public ?BoundReason $boundReason = null,
    ) {
    }

    /**
     * The same message with the writer of its send (2.11.0, sent copy only).
     */
    public function withOnBehalfOf(?OnBehalfOf $onBehalfOf): self
    {
        return $this->copy(['onBehalfOf' => $onBehalfOf]);
    }

    /**
     * The same message with other bodies (2.11.0, audit ZFX-M2: a sent copy without MailKit's own tracking); the count of
     * blocked remote images follows the new HTML.
     */
    public function withBodies(string $text, ?string $html, string $snippet): self
    {
        return $this->copy(['text' => $text, 'html' => $html, 'snippet' => mb_substr($snippet, 0, self::MAX_SNIPPET), 'remoteImagesBlocked' => $html !== null ? MailHtmlSanitizer::blockedImages($html) : 0]);
    }

    /**
     * @param array<string, mixed> $changes constructor argument name => value
     */
    private function copy(array $changes): self
    {
        $arguments = [
            'mailbox'             => $this->mailbox,
            'provider'            => $this->provider,
            'folder'              => $this->folder,
            'id'                  => $this->id,
            'providerThreadId'    => $this->providerThreadId,
            'threadKey'           => $this->threadKey,
            'internetMessageId'   => $this->internetMessageId,
            'inReplyTo'           => $this->inReplyTo,
            'references'          => $this->references,
            'from'                => $this->from,
            'sender'              => $this->sender,
            'replyTo'             => $this->replyTo,
            'to'                  => $this->to,
            'cc'                  => $this->cc,
            'bcc'                 => $this->bcc,
            'subject'             => $this->subject,
            'snippet'             => $this->snippet,
            'text'                => $this->text,
            'html'                => $this->html,
            'remoteImagesBlocked' => $this->remoteImagesBlocked,
            'receivedAt'          => $this->receivedAt,
            'sentAt'              => $this->sentAt,
            'fromMailbox'         => $this->fromMailbox,
            'listId'              => $this->listId,
            'attachments'         => $this->attachments,
            'authentication'      => $this->authentication,
            'oversized'           => $this->oversized,
            'origin'              => $this->origin,
            'onBehalfOf'          => $this->onBehalfOf,
            'rawMime'             => $this->rawMime,
            'boundReason'         => $this->boundReason,
        ];

        return new self(...array_replace($arguments, $changes));
    }
}
