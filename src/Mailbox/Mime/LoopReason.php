<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

/**
 * Why {@see LoopDetector} says no person wrote a message (2.14.0). Log the value; never answer such a message.
 */
enum LoopReason: string
{
    /** `Auto-Submitted` other than `no` (RFC 3834). */
    case AutoSubmitted = 'auto_submitted';

    /** `X-Autoreply`, `X-Autorespond` or `X-Autoresponder`. */
    case AutoReplyHeader = 'auto_reply_header';

    /** `Precedence: bulk | list | junk | auto_reply`. */
    case BulkPrecedence = 'bulk_precedence';

    /** `List-Id` or `List-Unsubscribe` (RFC 2369 / 2919). */
    case ListHeader = 'list_header';

    /** A null return path (`<>`: a bounce or a delivery report). */
    case NullReturnPath = 'null_return_path';

    /** The host's own marker header (one of its notifications came back). */
    case OwnMarker = 'own_marker';

    /** A Message-ID at the host's own domain (its own message came back). */
    case OwnMessageId = 'own_message_id';

    /** A From address at the host's own domain, where no person sends from. */
    case OwnDomainSender = 'own_domain_sender';
}
