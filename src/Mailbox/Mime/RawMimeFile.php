<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

use Nowo\MailKitBundle\Graph\Inbound\InboundFileTypes;

/**
 * A file of a raw message (2.14.0): an attachment, an inline part (an image referenced by `cid:`), a `message/rfc822`
 * part (kept as a file, never parsed) or any non-body leaf. Everything here is untrusted sender data: the name is the
 * declared one (RFC 2047 / RFC 2231 decoded, control characters removed, at most 255 characters), the type is the
 * declared `Content-Type` (sniff the bytes before trusting it; see {@see InboundFileTypes}).
 */
final readonly class RawMimeFile
{
    /**
     * @param string $name declared file name ('attachment' when none)
     * @param string $declaredType declared content type, lower case, without parameters
     * @param string $bytes decoded content ('' when {@see $oversized})
     * @param bool $inline `Content-Disposition: inline` or a `Content-ID`
     * @param string|null $contentId the `Content-ID` without angle brackets (at most 255 characters)
     * @param bool $oversized over {@see RawMimeLimits::$maxFileBytes}: not decoded, no bytes (refuse it by size)
     */
    public function __construct(
        public string $name,
        public string $declaredType,
        public string $bytes,
        public bool $inline,
        public ?string $contentId,
        public bool $oversized = false,
    ) {
    }
}
