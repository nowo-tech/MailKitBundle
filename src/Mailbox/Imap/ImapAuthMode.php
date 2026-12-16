<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Port\MailboxTokenProviderInterface;

/**
 * How an IMAP account logs in (2.12.0): a password (`LOGIN`, only ever sent inside TLS) or an OAuth 2.0 access token
 * (`AUTHENTICATE XOAUTH2`) asked from the host's {@see MailboxTokenProviderInterface}.
 */
enum ImapAuthMode: string
{
    /** `LOGIN` with the account's password. */
    case Password = 'password';

    /** `AUTHENTICATE XOAUTH2` with the mailbox's current access token. */
    case XOAuth2 = 'xoauth2';
}
