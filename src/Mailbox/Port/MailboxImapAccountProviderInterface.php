<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Port;

use Nowo\MailKitBundle\Mailbox\Exception\MailboxGrantFailure;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxTokenUnavailable;
use Nowo\MailKitBundle\Mailbox\Imap\ImapAccount;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxProvider;

/**
 * Host port (2.12.0, required with `mailboxes.imap.enabled`): the IMAP account of a mailbox whose directory entry has
 * the provider {@see MailboxProvider::Imap} (REQ-RUNTIME-004: the settings come
 * from your provider, from the database or `.env`). Asked once per operation, never cached by MailKit, so a change
 * applies at once.
 *
 * Keep the password in encrypted storage (an InstanceSettings encrypted field or a RuntimeEnv encrypted value) and
 * build the {@see ImapAccount} from it here. MailKit validates every value again (TLS mandatory, no control
 * characters) and checks the server address with its env-only guard (`mailboxes.imap.allowed_hosts`,
 * `mailboxes.imap.allow_private`), so an administrator who can edit the settings cannot point the credentials at an
 * internal host.
 */
interface MailboxImapAccountProviderInterface
{
    /**
     * The account of the mailbox.
     *
     * @throws MailboxGrantFailure the mailbox has no usable IMAP account any more (it is paused)
     * @throws MailboxTokenUnavailable a transient lookup failure (retried by Messenger)
     */
    public function imapAccount(MailboxId $mailbox): ImapAccount;
}
