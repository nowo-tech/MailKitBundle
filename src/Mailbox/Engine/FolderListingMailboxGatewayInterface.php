<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxProviderFailure;
use Nowo\MailKitBundle\Mailbox\Value\MailboxFolderTree;

/**
 * A provider that can list the folders of a mailbox (2.13.0: Microsoft Graph). Optional: a gateway without it (Gmail,
 * IMAP, a host's own) makes {@see MailboxFolderReader} answer "not supported".
 *
 * @internal
 */
interface FolderListingMailboxGatewayInterface
{
    /**
     * The folder tree within the limits; a limit cuts the list, it does not fail the call.
     *
     * @throws MailboxGrantFailure
     * @throws MailboxProviderFailure
     */
    public function folders(MailboxSession $session, FolderTreeLimits $limits): MailboxFolderTree;
}
