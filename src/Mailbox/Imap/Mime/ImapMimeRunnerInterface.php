<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap\Mime;

/**
 * Runs the MIME library's parse of one whole message (2.12.0, audit ZLD-v3): in this process or in a child process
 * with hard CPU-time and memory limits.
 *
 * @internal
 */
interface ImapMimeRunnerInterface
{
    /**
     * The parsed bodies and attachments, or null when the library could not read the message.
     *
     * @throws ImapMimeAborted the parse was stopped (limits, crash): the caller keeps the headers only
     */
    public function run(string $raw): ?ImapMimeResult;
}
