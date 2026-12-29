<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Contract;

/**
 * Host hook of `nowo:mail-kit:mailbox:purge` (2.17.0, LH-PURGE-HOOKS): the mailboxes whose rows the host keeps (a
 * legal hold, for example). Optional: without a host service the purge keeps nothing ({@see
 * \Nowo\MailKitBundle\Mailbox\Port\NoMailboxPurgeHold}).
 *
 * Asked once per batch, never once per row, inside the unit of work that deletes the batch. Read only. When it throws,
 * the purge keeps the whole batch. The answer is never kept between runs, so a lift releases the rows on the next run.
 * The send rows, writers, tracked links and drafts of a kept mailbox stay as they are; the run counts them (`kept`).
 */
interface MailboxPurgeHoldInterface
{
    /**
     * @param list<string> $mailboxIds the mailboxes of the batch
     *
     * @return list<string> those to keep
     */
    public function heldMailboxes(array $mailboxIds): array;
}
