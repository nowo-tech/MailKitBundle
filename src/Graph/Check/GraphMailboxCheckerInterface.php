<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Check;

use Nowo\MailKitBundle\Graph\GraphMailbox;

/**
 * Public port (2.10.0): checks an app-only Microsoft Graph mailbox before the first real send — (1) the Entra token
 * endpoint accepts the app's client credentials, (2) that token may open the mailbox (application permissions granted,
 * application access policy including it). Nothing is sent and no message is read: the mailbox step reads only the id
 * of the inbox folder.
 *
 * Registered (public alias) when `nowo_mail_kit.graph.enabled` is true. Delegated mailboxes (`mailboxes.graph`) are not
 * covered: their token comes from the host's own OAuth flow.
 *
 * The answer is a value, never an exception for a refused or unreachable mailbox; it carries fixed reason codes, HTTP
 * statuses and short error codes only — never the secret, the token, a response body or the address. `ok` proves read
 * access to the mailbox, not the right to send (`Mail.Send` is not tested).
 *
 * The checker checks whatever mailbox it is given: callers must check only profiles the current user may manage.
 */
interface GraphMailboxCheckerInterface
{
    /**
     * Runs the token step, then (only when it succeeded) the mailbox step.
     */
    public function check(GraphMailbox $mailbox): GraphMailboxCheck;
}
