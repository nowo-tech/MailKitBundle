<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use Nowo\MailKitBundle\Mailbox\Imap\ImapParsedAttachment;

/**
 * What the MIME library read from a message (2.12.0): bodies (valid UTF-8) and attachments.
 *
 * @internal
 */
final readonly class ImapMimeResult
{
    /**
     * @param list<ImapParsedAttachment> $attachments
     */
    public function __construct(
        public ?string $text,
        public ?string $html,
        public array $attachments,
    ) {
    }
}
