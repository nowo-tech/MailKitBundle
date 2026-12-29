<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Event;

use Nowo\MailKitBundle\Mailbox\Value\AttachmentRef;
use Nowo\MailKitBundle\Mailbox\Value\AttachmentUnavailableReason;
use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\ProviderAttachmentId;
use Nowo\MailKitBundle\Mailbox\Value\ProviderMessageId;

use function hash;
use function substr;

/**
 * An attachment of a message the sink has just stored is unavailable at the provider (2.17.0): its read answered a
 * permanent error (HTTP 400, 404 or 410), so it is listed with {@see AttachmentRef::$unavailable} and never read again.
 * Dispatched once per attachment, when the sink answers `stored` (a duplicate delivery dispatches nothing). Ids only:
 * no provider answer, file name or address.
 *
 * `$fingerprint` is stable for one mailbox, message and attachment (32 hexadecimal characters), so a host can group or
 * deduplicate its reports.
 */
final readonly class MailboxAttachmentUnavailableEvent
{
    /** Stable fingerprint of one unavailable attachment (32 hexadecimal characters). */
    public string $fingerprint;

    /**
     * Carries the mailbox, the folder, the message, the attachment and the reason.
     */
    public function __construct(
        public MailboxId $mailbox,
        public FolderRef $folder,
        public ProviderMessageId $message,
        public ProviderAttachmentId $attachment,
        public AttachmentUnavailableReason $reason,
    ) {
        $this->fingerprint = self::fingerprintOf($mailbox, $message, $attachment);
    }

    /**
     * The stable fingerprint of one attachment of one message of one mailbox (SHA-256, first 32 hexadecimal characters).
     */
    public static function fingerprintOf(MailboxId $mailbox, ProviderMessageId $message, ProviderAttachmentId $attachment): string
    {
        return substr(hash('sha256', "mail-kit:attachment-unavailable\0" . $mailbox->value . "\0" . $message->value . "\0" . $attachment->value), 0, 32);
    }
}
