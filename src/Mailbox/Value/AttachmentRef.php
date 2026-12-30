<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use Nowo\MailKitBundle\Mailbox\Service\MailboxAttachmentReaderInterface;

/**
 * An attachment of a synced message, without its content (2.5.0): provider id, kind, neutralised file name, declared
 * content type (validated `type/subtype`, else `application/octet-stream`), declared size, inline flag and the
 * Content-ID an inline image is referenced by (`cid:`). Only {@see AttachmentKind::File} is downloadable.
 *
 * 2.17.0: `$unavailable` is set when the provider answered the attachment's read with a permanent error (HTTP 404 or
 * 410 while syncing): the attachment is listed without its Content-ID, it is not downloadable and MailKit never reads it again.
 * Store the flag with the message (for example to show "attachment unavailable" in an inbox).
 */
final readonly class AttachmentRef
{
    /**
     * @param string $filename neutralised name (no path, no control or bidi characters)
     * @param string $contentType declared type (not trusted: the reader detects the type from the bytes)
     * @param int $size declared size in bytes (0 when unknown)
     * @param string|null $contentId Content-ID without angle brackets, for inline parts
     * @param AttachmentUnavailableReason|null $unavailable why the provider cannot read it (2.17.0), null when readable
     */
    public function __construct(
        public ProviderAttachmentId $id,
        public AttachmentKind $kind,
        public string $filename,
        public string $contentType,
        public int $size,
        public bool $inline,
        public ?string $contentId,
        public ?AttachmentUnavailableReason $unavailable = null,
    ) {
    }

    /**
     * True when {@see MailboxAttachmentReaderInterface::open()} can read it (2.17.0: never when it is unavailable).
     */
    public function isDownloadable(): bool
    {
        return $this->kind === AttachmentKind::File && !$this->unavailable instanceof AttachmentUnavailableReason;
    }

    /**
     * True when the provider answered its read with a permanent error (2.17.0): show it as unavailable, never open it.
     */
    public function isUnavailable(): bool
    {
        return $this->unavailable instanceof AttachmentUnavailableReason;
    }
}
