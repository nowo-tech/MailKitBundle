<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Service;

use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxNotActive;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxTokenUnavailable;
use Nowo\MailKitBundle\Mailbox\Value\MailboxFolderTree;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;

/**
 * The folders of a delegated mailbox (2.13.0), so its owner can choose which ones to follow. Read only.
 */
interface MailboxFolderReaderInterface
{
    /**
     * Reads the folder tree from the provider now, within the limits of `mailboxes.folder_tree`. Nothing is cached or
     * stored: call it when somebody opens the folder picker, not on every page. Check in your application that the
     * caller may see this mailbox: folder names are personal data.
     *
     * @throws MailboxNotActive the mailbox is paused or unknown (start it with its inbox first)
     * @throws MailboxGrantFailure the grant is gone or lacks a scope (the mailbox is paused)
     * @throws MailboxTokenUnavailable the host has no token right now
     * @throws MailboxProviderFailure `not_supported` for a provider without folder listing (Gmail, IMAP; no provider
     *                                call is made), `transient` (also when no folder could be read in time),
     *                                `refused`, `too_large` or `not_found`
     */
    public function tree(MailboxId $mailbox): MailboxFolderTree;
}
