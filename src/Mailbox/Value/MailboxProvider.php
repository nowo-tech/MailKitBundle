<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use Nowo\MailKitBundle\Mailbox\Service\MailboxSenderInterface;

/**
 * Provider of a delegated mailbox: Microsoft Graph (2.5.0, sync and send), Gmail (phase B2, **send-only**) or IMAP
 * (2.12.0, **read-only**: sync of one folder; sending stays on the Mailer).
 *
 * Owner decision D-20261124-09: a Gmail mailbox only sends. The host requests exactly `openid email
 * https://www.googleapis.com/auth/gmail.send`; there is no `gmail.readonly` (so no CASA assessment), no inbox, no folder,
 * no sync, no attachment download and no sent copy. Hosts show it plainly in their UI ({@see isSendOnly()}).
 */
enum MailboxProvider: string
{
    /** Microsoft Graph, delegated permissions (Microsoft 365 and Outlook.com): sync and send. */
    case Graph = 'graph';

    /** Gmail API, send-only (scope `gmail.send`; D-20261124-09). */
    case Gmail = 'gmail';

    /** IMAP (2.12.0), read-only: one folder synced, each kept message flagged `\Seen` and moved to a processed folder. */
    case Imap = 'imap';

    /**
     * True when the provider only sends: no inbox, no followed folder, no sync, no attachment download, no sent copy.
     */
    public function isSendOnly(): bool
    {
        return $this === self::Gmail;
    }

    /**
     * True when MailKit only reads the mailbox (2.12.0: IMAP): {@see MailboxSenderInterface}
     * refuses it; send through the Mailer.
     */
    public function isReadOnly(): bool
    {
        return $this === self::Imap;
    }

    /**
     * True when the provider pushes change notifications (Microsoft Graph subscriptions); the others are swept only.
     */
    public function hasChangeNotifications(): bool
    {
        return $this === self::Graph;
    }
}
