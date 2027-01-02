<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Contract;

/**
 * Host hook of `nowo:mail-kit:mailbox:purge` (2.17.0, LH-PURGE-HOOKS): the mailboxes whose rows the host keeps (a
 * legal hold, for example). Optional: without a host service the purge keeps nothing ({@see
 * \Nowo\MailKitBundle\Mailbox\Port\NoMailboxPurgeHold}).
 *
 * Asked once per batch, never once per row, inside the unit of work that deletes the batch. The leftover drafts
 * (`--drafts`) are deleted at the provider, outside any transaction: it is asked for their batch and again for each
 * draft right before it is deleted. Read only. When it throws, the purge keeps the whole batch; in a transaction on the
 * mailbox connection it runs in a savepoint, so its own failed SQL does not end the run. The answer is never kept
 * between runs, so a lift releases the rows on the next run.
 * The send rows, writers, tracked links and drafts of a kept mailbox stay as they are; the run counts them (`kept`).
 *
 * 2.19.0: `--dry-run` asks it too, to report what would be kept. 2.20.0: `--drafts` also asks it right before it disconnects a
 * mailbox that the directory no longer knows.
 *
 * It covers this command only: any other disconnect of a mailbox deletes its rows without asking. For a mailbox under a hold do not
 * call `disconnect()`, do not let the directory answer null, and do not stop following a folder and then resume (the next
 * sweep drops the messages of that folder that waited for the resume). Pausing is safe (2.20.0).
 */
interface MailboxPurgeHoldInterface
{
    /**
     * Ids are compared exactly: another case, or spaces, is another mailbox. Ids that were not asked for are ignored.
     *
     * @param list<string> $mailboxIds the mailboxes of the batch
     *
     * @return list<string> those to keep (an integer is read as its string; any other type keeps the whole batch)
     */
    public function heldMailboxes(array $mailboxIds): array;
}
