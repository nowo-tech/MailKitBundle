<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

/**
 * Why {@see RawMimeReader} refused a raw message (2.14.0): one reason per limit, plus `unparsable` for a message that
 * is not RFC 5322 at all. A file over the per-file limit is not a rejection: it comes out with
 * {@see RawMimeFile::$oversized} set and no bytes.
 */
enum RawMimeRejection: string
{
    /** Empty, no header field, a multipart without a usable boundary. */
    case Unparsable = 'unparsable';

    /** Over {@see RawMimeLimits::$maxRawBytes} (checked before anything else is read). */
    case TooLarge = 'too_large';

    /**
     * More than {@see RawMimeLimits::$maxParts} MIME entities, multiparts included, or more than `max_parts` × 1000
     * lines that look like a delimiter but are not one.
     */
    case TooManyParts = 'too_many_parts';

    /** Multiparts nested deeper than {@see RawMimeLimits::$maxDepth}. */
    case TooDeep = 'too_deep';

    /** A header block (top level or of a part) over {@see RawMimeLimits::$maxHeaderBytes}. */
    case HeadersTooLarge = 'headers_too_large';

    /** A header block with more than {@see RawMimeLimits::$maxHeaders} fields. */
    case TooManyHeaders = 'too_many_headers';

    /** An entity with more than one `Content-Type`, `Content-Transfer-Encoding` or `Content-Disposition` field. */
    case Ambiguous = 'ambiguous';
}
