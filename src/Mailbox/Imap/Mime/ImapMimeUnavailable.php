<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use RuntimeException;

/**
 * The isolated MIME parse could not run for a reason of the machine, not of the message (2.12.0, audit ZLD-v4-L-2): the
 * exchange directory or file could not be written (disk full), the child could not be started, its binary is missing
 * or not a PHP CLI, or its result could not be read back. The operation fails as transient: the message is retried
 * later, never acknowledged as unreadable.
 *
 * @internal
 */
final class ImapMimeUnavailable extends RuntimeException
{
}
