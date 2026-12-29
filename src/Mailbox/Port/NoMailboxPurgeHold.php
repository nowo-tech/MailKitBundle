<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Port;

use Nowo\MailKitBundle\Mailbox\Contract\MailboxPurgeHoldInterface;

/**
 * Default purge hold hook (2.17.0): keeps no mailbox, so the purge behaves as before.
 */
final class NoMailboxPurgeHold implements MailboxPurgeHoldInterface
{
    /**
     * Keeps nothing.
     */
    public function heldMailboxes(array $mailboxIds): array
    {
        return [];
    }
}
