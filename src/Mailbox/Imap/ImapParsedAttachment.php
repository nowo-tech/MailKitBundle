<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

/**
 * One attachment part of a parsed message (2.12.0), decoded, held in memory for the current operation only.
 *
 * @internal
 */
final readonly class ImapParsedAttachment
{
    /**
     * @param string|null $filename declared name (not neutralised yet)
     * @param string $contentType declared type, lower-case (not trusted)
     * @param string|null $contentId Content-ID without angle brackets
     * @param string $content decoded bytes
     */
    public function __construct(
        public ?string $filename,
        public string $contentType,
        public bool $inline,
        public ?string $contentId,
        public string $content,
    ) {
    }
}
