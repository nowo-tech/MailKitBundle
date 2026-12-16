<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

use RuntimeException;

/**
 * The MIME parse was stopped by the message (2.12.0): over its CPU time or memory, killed, crashed or answered nothing
 * readable. The message is then handled like an oversized one (headers only, acknowledged, never parsed again). A
 * failure of the machinery itself is {@see ImapMimeUnavailable} instead.
 *
 * @internal
 */
final class ImapMimeAborted extends RuntimeException
{
    /** Over its time (the deadline, `timeout`, the CPU limit). */
    public const TIME = 'parse_time';

    /** Out of memory (`memory_limit` or the address-space limit). */
    public const MEMORY = 'parse_memory';

    /** Ended with an error, or answered nothing readable. */
    public const CRASH = 'parse_crash';

    /**
     * @param string $reason one of the constants
     */
    public function __construct(string $message, public readonly string $reason = self::CRASH)
    {
        parent::__construct($message);
    }
}
