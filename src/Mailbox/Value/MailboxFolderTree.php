<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

/**
 * The folders of a delegated mailbox at one moment (2.13.0), as a flat list: every folder once, a parent always before
 * its children (so the parents never form a loop). MailKit stores none of it.
 */
final readonly class MailboxFolderTree
{
    /**
     * @param list<MailboxFolder> $folders parents before children, in the provider's order within a folder
     * @param bool $truncated the list is not whole: a limit of `mailboxes.folder_tree` stopped it, a folder could not
     *                        be followed (unusable id) or went away while it was read
     * @param bool $wellKnownNamesRead false when the provider did not answer for every well-known name: a null
     *                                 {@see MailboxFolder::$wellKnownName} then proves nothing
     */
    public function __construct(
        public MailboxId $mailbox,
        public array $folders,
        public bool $truncated,
        public bool $wellKnownNamesRead,
    ) {
    }
}
