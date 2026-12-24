<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Mime;

use RuntimeException;

/**
 * A raw message {@see RawMimeReader} refused (2.14.0). The message is fixed text naming the reason only: never a header,
 * an address or a byte of the content.
 */
final class RawMimeRejected extends RuntimeException
{
    /**
     * @param RawMimeRejection $reason the limit that was reached (or `unparsable`)
     */
    public function __construct(public readonly RawMimeRejection $reason)
    {
        parent::__construct('Raw MIME message refused: ' . $reason->value . '.');
    }
}
