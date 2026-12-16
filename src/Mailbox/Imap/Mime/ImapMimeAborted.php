<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use RuntimeException;

/**
 * The MIME parse was stopped (2.12.0): over its CPU time or memory, killed, crashed or answered nothing readable. The
 * message is then handled like an oversized one (headers only, acknowledged, never parsed again).
 *
 * @internal
 */
final class ImapMimeAborted extends RuntimeException
{
}
