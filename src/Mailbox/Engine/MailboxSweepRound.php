<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Engine;

use Throwable;

/**
 * Outcome of one round over every active mailbox (2.18.1, {@see MailboxSyncEngine::sweepRound()} and
 * {@see MailboxSyncEngine::renewRound()}). The two failures come from the host application, the message bus or the
 * database: their messages may hold personal data and are never printed or logged.
 *
 * @internal
 */
final readonly class MailboxSweepRound
{
    /**
     * @param int $done folder sweeps enqueued, or mailboxes whose subscriptions were checked
     * @param int $failed mailboxes that failed (each has one warning in the log)
     * @param Throwable|null $failure the first failure of one mailbox
     * @param Throwable|null $general the first failure that is not about one mailbox: the round did not reach all of them
     */
    public function __construct(
        public int $done,
        public int $failed,
        public ?Throwable $failure = null,
        public ?Throwable $general = null,
    ) {
    }

    /**
     * Whether every active mailbox was reached and none failed.
     */
    public function isComplete(): bool
    {
        return $this->failed === 0 && !$this->general instanceof Throwable;
    }
}
