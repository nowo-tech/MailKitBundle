<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use DateTimeImmutable;
use Nowo\MailKitBundle\Mailbox\Service\PausedMailboxesInterface;

/**
 * One paused mailbox of {@see PausedMailboxesInterface} (2.20.0): its id, which pause it is and since when. No address,
 * tenant or grant-failure reason.
 */
final readonly class PausedMailbox
{
    /**
     * @param MailboxStatus $status {@see MailboxStatus::PausedByHost} or {@see MailboxStatus::PausedGrant}
     * @param DateTimeImmutable $since last change of the mailbox row (`updated_at`)
     */
    public function __construct(
        public MailboxId $mailbox,
        public MailboxStatus $status,
        public DateTimeImmutable $since,
    ) {
    }
}
