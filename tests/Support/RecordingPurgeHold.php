<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Tests\Support;

use Closure;
use Nowo\MailKitBundle\Mailbox\Contract\MailboxPurgeHoldInterface;
use RuntimeException;

use function in_array;

/**
 * A host purge hold hook for tests (2.17.0): keeps the listed mailboxes, records every call, can throw, and runs an
 * optional callback on each call (to interleave another run).
 */
final class RecordingPurgeHold implements MailboxPurgeHoldInterface
{
    /** @var list<list<string>> */
    public array $calls = [];

    /**
     * @param list<string> $held
     * @param (Closure(list<string>): void)|null $during
     */
    public function __construct(
        public array $held = [],
        public bool $throw = false,
        public ?Closure $during = null,
        public bool $answerUnknown = false,
    ) {
    }

    public function heldMailboxes(array $mailboxIds): array
    {
        $this->calls[] = $mailboxIds;
        if ($this->during instanceof Closure) {
            ($this->during)($mailboxIds);
        }
        if ($this->throw) {
            throw new RuntimeException('hold service down (secret detail)');
        }
        $kept = [];
        foreach ($mailboxIds as $id) {
            if (in_array($id, $this->held, true)) {
                $kept[] = $id;
            }
        }
        if ($this->answerUnknown) {
            // Ids that were not asked, and junk, are ignored by the kit.
            $kept[] = 'mbx-not-asked';
            $kept[] = 42;
        }

        return $kept; // @phpstan-ignore return.type (junk on purpose: the kit ignores it)
    }
}
