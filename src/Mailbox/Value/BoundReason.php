<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

/**
 * Why a synced message reached the sink bounded — without its body, attachments or raw source (2.15.0,
 * {@see SyncedMessage::$boundReason}). One case per limit the IMAP sync really enforces; the Microsoft Graph sync
 * (2.15.1) only ever sets {@see self::SizeTooLarge}. Stable string values, and no message data ever goes in here.
 * Null on {@see SyncedMessage} when the message was read whole.
 */
enum BoundReason: string
{
    /**
     * Over `limits.max_message_bytes`: IMAP (the server's `RFC822.SIZE`, or the partial fetch went past the cap) or,
     * since 2.15.1, Microsoft Graph (the message read went past the cap; only the envelope was read).
     */
    case SizeTooLarge = 'size_too_large';

    /** The top-level header section is over 256 KiB (`ImapMessageParser::MAX_MIME_HEADER_BYTES`). */
    case HeadersTooLarge = 'headers_too_large';

    /** One unfolded header field (top level or of a part) is over 16 KiB (`MAX_HEADER_FIELD_BYTES`). */
    case HeaderFieldTooLarge = 'header_field_too_large';

    /** The address fields of all header blocks are over `MAX_ADDRESS_WORDS` address words. */
    case TooManyAddresses = 'too_many_addresses';

    /**
     * A part's header block is over `MAX_PART_HEADER_LINES` lines or `MAX_PART_HEADER_BYTES`, or all part headers
     * together are over `MAX_PART_HEADERS_TOTAL_BYTES`.
     */
    case PartHeadersTooLarge = 'part_headers_too_large';

    /** More than `MAX_MIME_PARTS` MIME parts (all levels), boundary markers included. */
    case TooManyParts = 'too_many_parts';

    /** Multiparts nested deeper than `MAX_MIME_DEPTH`. */
    case TooDeep = 'too_deep';

    /** The nested multiparts add up to more than the message plus `MIME_NESTED_SLACK`. */
    case NestingTooLarge = 'nesting_too_large';

    /** Over `imap.max_parse_bytes` (lowered to `memory_limit` / 16), counted after the LF to CRLF conversion. */
    case ParseTooLarge = 'parse_too_large';

    /** The isolated MIME parse exceeded `imap.parse_timeout` (CPU time or wall clock). */
    case ParseTimeout = 'parse_timeout';

    /** The isolated MIME parse ran out of memory. */
    case ParseMemory = 'parse_memory';

    /** The isolated MIME parse crashed or answered nothing readable. */
    case ParseCrashed = 'parse_crashed';
}
