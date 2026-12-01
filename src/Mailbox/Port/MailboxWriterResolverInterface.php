<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Port;

/**
 * SPI (2.11.0, `nowo_mail_kit.mailboxes.writer_resolver`): the writer ids of a host user — the `OnBehalfOf::$id` values
 * your sends on behalf carry — for the UserKit export provider and eraser (`mailbox_writers`). The default
 * {@see DefaultMailboxWriterResolver} uses `getId()`. Must keep no per-user state (FrankenPHP worker mode).
 */
interface MailboxWriterResolverInterface
{
    /**
     * Distinct writer ids of the user; empty when it has none.
     *
     * @return list<string>
     */
    public function writerIdsFor(object $user): array;
}
