<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Imap;

use Nowo\MailKitBundle\Mailbox\Value\MailboxAccessToken;

/**
 * Readiness / *Test connection* of an IMAP account (2.12.0), for a settings screen: it runs before the account is
 * saved, so it takes the account itself. It connects through the host guard with TLS, logs in, opens the followed
 * folder read-only and checks that the processed folder exists; it never reads, flags or moves a message and never
 * creates a folder. Never throws for a server, TLS, login or folder failure: the result names it.
 */
interface ImapConnectionProbeInterface
{
    /**
     * Probes the account.
     *
     * @param MailboxAccessToken|null $token the access token of an XOAUTH2 account (ignored with a password)
     */
    public function probe(ImapAccount $account, ?MailboxAccessToken $token = null): ImapProbeResult;
}
