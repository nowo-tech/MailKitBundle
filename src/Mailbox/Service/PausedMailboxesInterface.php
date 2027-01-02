<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Service;

use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Nowo\MailKitBundle\Mailbox\Value\MailboxStatus;
use Nowo\MailKitBundle\Mailbox\Value\PausedMailbox;

/**
 * The paused mailboxes MailKit knows, for the host's administration (2.19.0). Every mailbox of the application: MailKit
 * knows no tenant, so the host maps the ids to its own and shows each person only what they may see. No provider call.
 */
interface PausedMailboxesInterface
{
    /** Most mailboxes of one page. */
    public const MAX_LIMIT = 500;

    /**
     * One page of the mailboxes in this pause, ordered by id. The next page starts after the last id of this one; a page
     * shorter than `$limit` is the last.
     *
     * @param MailboxStatus $status {@see MailboxStatus::PausedByHost} or {@see MailboxStatus::PausedGrant}
     * @param MailboxId|null $after the last mailbox of the previous page, null for the first page
     * @param int $limit 1 to {@see MAX_LIMIT}
     *
     * @throws InvalidArgumentException on another status or a limit out of range
     *
     * @return list<PausedMailbox>
     */
    public function paused(MailboxStatus $status = MailboxStatus::PausedByHost, ?MailboxId $after = null, int $limit = 100): array;
}
