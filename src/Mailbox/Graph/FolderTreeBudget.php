<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Graph;

use Nowo\MailKitBundle\Mailbox\Engine\FolderTreeLimits;
use Psr\Clock\ClockInterface;

/**
 * Provider calls and seconds left to **one** folder listing (2.13.0): built per listing and dropped with it, never kept
 * by a service (FrankenPHP worker mode).
 *
 * @internal
 */
final class FolderTreeBudget
{
    private int $calls;

    private readonly float $deadline;

    /**
     * Starts counting now.
     */
    public function __construct(FolderTreeLimits $limits, private readonly ClockInterface $clock)
    {
        $this->calls    = $limits->maxCalls;
        $this->deadline = $this->now() + $limits->maxSeconds;
    }

    /**
     * Takes one provider call; false when no call or no time is left.
     */
    public function take(): bool
    {
        if ($this->calls < 1 || $this->isExpired()) {
            return false;
        }
        // @igor-ignore - A budget is built per listing (one service call) and never shared.
        --$this->calls;

        return true;
    }

    /**
     * True when the time is over.
     */
    public function isExpired(): bool
    {
        return $this->secondsLeft() <= 0.0;
    }

    /**
     * Seconds left, zero or less when the time is over.
     */
    public function secondsLeft(): float
    {
        return $this->deadline - $this->now();
    }

    private function now(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
