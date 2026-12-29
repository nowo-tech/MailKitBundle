<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Infrastructure\Store;

use Nowo\MailKitBundle\Mailbox\Contract\MailboxPurgeHoldInterface;
use Nowo\MailKitBundle\Mailbox\Port\NoMailboxPurgeHold;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_sum;
use function array_values;
use function is_string;

/**
 * One run of `nowo:mail-kit:mailbox:purge` (2.17.0, LH-PURGE-HOOKS): asks the host's {@see MailboxPurgeHoldInterface}
 * once per batch and counts the rows kept. Created for one run and dropped after it: no answer is kept between runs
 * (worker mode). Fail closed: a hook that throws keeps the whole batch, with one warning naming the mailbox ids only.
 */
final class MailboxPurgeRun
{
    /** Counter of the send rows kept. */
    public const SENDS = 'sends';

    /** Counter of the writer rows kept. */
    public const WRITERS = 'writers';

    /** Counter of the tracked-link rows kept. */
    public const LINKS = 'links';

    /** Counter of the drafts kept. */
    public const DRAFTS = 'drafts';

    /** @var array{sends: int, writers: int, links: int, drafts: int} */
    private array $kept = [self::SENDS => 0, self::WRITERS => 0, self::LINKS => 0, self::DRAFTS => 0];

    /**
     * @param MailboxPurgeHoldInterface $holds the host hook (default: keeps nothing)
     */
    public function __construct(
        private readonly MailboxPurgeHoldInterface $holds = new NoMailboxPurgeHold(),
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The mailboxes of one batch the host keeps (one call of the hook; only the ids asked are taken from its answer).
     * All of them when the hook throws.
     *
     * @param list<string> $mailboxIds
     *
     * @return array<string, true> the kept ids
     */
    public function held(array $mailboxIds): array
    {
        $asked = array_fill_keys($mailboxIds, true);
        if ($asked === []) {
            return [];
        }

        try {
            $answer = $this->holds->heldMailboxes(array_values(array_map('strval', array_keys($asked))));
        } catch (Throwable $failure) {
            $this->logger?->warning('Mailbox purge hold hook failed; the batch is kept.', ['bundle' => 'NowoMailKitBundle', 'mailboxes' => array_values(array_map('strval', array_keys($asked))), 'error' => $failure::class]);

            return $asked;
        }
        $held = [];
        foreach ($answer as $id) {
            if (is_string($id) && isset($asked[$id])) {
                $held[$id] = true;
            }
        }

        return $held;
    }

    /**
     * Adds rows kept because of the hook.
     *
     * @param self::DRAFTS|self::LINKS|self::SENDS|self::WRITERS $what
     */
    public function keep(string $what, int $rows): void
    {
        // @igor-ignore - Per-run counter: the command creates a new run object for each run; it is never a service.
        $this->kept[$what] += $rows;
    }

    /**
     * Rows kept because of the hook, per kind.
     *
     * @return array{sends: int, writers: int, links: int, drafts: int}
     */
    public function keptByKind(): array
    {
        return $this->kept;
    }

    /**
     * Rows kept because of the hook, in all.
     */
    public function kept(): int
    {
        return array_sum($this->kept);
    }
}
