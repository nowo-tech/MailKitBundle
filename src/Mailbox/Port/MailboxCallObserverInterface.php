<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Port;

use Nowo\MailKitBundle\Mailbox\Value\ProviderCall;

/**
 * Optional host port (2.5.0, Q-MB-13): told after every provider call, for per-mailbox metering. Must not throw (an
 * exception is logged and ignored: metering never breaks sync); write asynchronously. 2.20.0: a storage conflict (a
 * deadlock, a lock wait timeout) during `disconnect()`, or inside a transaction that is open on the mailbox connection, is
 * not ignored: MySQL may have ended that transaction. After `acknowledge` (IMAP: the message was moved) it always is. With a
 * `mailboxes.connection` of its own, a conflict on your connection is only logged, except during `disconnect()`.
 */
interface MailboxCallObserverInterface
{
    /**
     * One provider call happened.
     */
    public function called(ProviderCall $call): void;
}
