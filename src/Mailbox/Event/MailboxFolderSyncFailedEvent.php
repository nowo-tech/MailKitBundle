<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Event;

use Nowo\MailKitBundle\Mailbox\Value\FolderRef;
use Nowo\MailKitBundle\Mailbox\Value\FolderSyncState;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;

/**
 * A followed folder's sweeps stopped on a provider refusal that is neither a grant failure nor transient (2.5.0, audit
 * ZAT-R1): an unrecognised answer, an oversized page, a folder Graph no longer knows. Dispatched once per transition
 * (the error is kept on the folder's cursor, shown by status() and cleared by the next good sweep). The mailbox stays
 * active; its other folders keep syncing. Ids only.
 *
 * Reason `folder_missing` (2.13.0): the folder was deleted from the mailbox. MailKit stops asking for it and reports none of
 * its messages as removed. Stop following it (or offer another folder) and call `start()`.
 *
 * **At most once**: the state is stored first, so a listener that throws or a worker that dies right then loses the
 * event. The truth is `status()` ({@see FolderSyncState::isMissing()}): read it too.
 */
final readonly class MailboxFolderSyncFailedEvent
{
    /**
     * @param string $reason `refused`, `too_large`, `not_found` or `folder_missing` (2.13.0)
     * @param string|null $providerCode the provider's error code (letters, digits, `.`, `_`, `-`; at most 80
     *                                  characters), when it sent one (2.10.1); the folder's `syncError` holds
     *                                  `<reason>:<providerCode>`
     */
    public function __construct(
        public MailboxId $mailbox,
        public FolderRef $folder,
        public string $reason,
        public ?string $providerCode = null,
    ) {
    }
}
