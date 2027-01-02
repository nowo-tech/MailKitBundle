<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Value;

use DateTimeImmutable;
use Nowo\MailKitBundle\Mailbox\Service\PausedMailboxesInterface;

/**
 * One paused mailbox of {@see PausedMailboxesInterface} (2.19.0): its id, which pause it is and since when. No address,
 * tenant or grant-failure reason.
 */
final readonly class PausedMailbox
{
    public function __construct(
        public MailboxId $mailbox,
        public MailboxStatus $status,
        public DateTimeImmutable $since,
    ) {
    }
}
