<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Infrastructure\Store;

use Doctrine\DBAL\Connection;
use Nowo\MailKitBundle\Concurrency\SavepointWrites;
use Nowo\MailKitBundle\Mailbox\Contract\MailboxPurgeHoldInterface;
use Nowo\MailKitBundle\Mailbox\Port\NoMailboxPurgeHold;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_sum;
use function array_values;
use function get_debug_type;
use function is_int;
use function is_string;
use function ksort;

use const SORT_STRING;

/**
 * One run of `nowo:mail-kit:mailbox:purge` (2.17.0, LH-PURGE-HOOKS): asks the host's {@see MailboxPurgeHoldInterface}
 * once per batch and counts the rows kept. Created for one run and dropped after it: no answer is kept between runs
 * (worker mode). Fail closed: a hook that throws keeps the whole batch, with one warning naming the mailbox ids only.
 * The same for an answer with an id that is neither a string nor an integer.
 *
 * 2.19.0: carries the limits of the run (one mailbox, dry run) and, for a dry run, what would be deleted per mailbox.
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

    private const SAVEPOINT = 'nowo_mail_kit_purge_hold';

    private const NONE = [self::SENDS => 0, self::WRITERS => 0, self::LINKS => 0, self::DRAFTS => 0];

    private ?int $sendsBefore = null;

    /** Mailboxes whose drafts could not be dealt with because the mailbox itself could not be read (2.18.1). */
    private int $failed = 0;

    /** @var array{sends: int, writers: int, links: int, drafts: int} */
    private array $kept = self::NONE;

    /** Drafts whose state could not be read (2.19.0). */
    private int $unread = 0;

    /** @var array<int|string, array{due: array{sends: int, writers: int, links: int, drafts: int}, kept: array{sends: int, writers: int, links: int, drafts: int}, gone: bool}> counts per mailbox of a dry run (2.19.0) */
    private array $mailboxes = [];

    /**
     * @param MailboxPurgeHoldInterface $holds the host hook (default: keeps nothing)
     * @param MailboxId|null $only 2.19.0: the one mailbox of the run (null: every mailbox)
     * @param bool $dryRun 2.19.0: count only, write nothing
     */
    public function __construct(
        private readonly MailboxPurgeHoldInterface $holds = new NoMailboxPurgeHold(),
        private readonly ?LoggerInterface $logger = null,
        public readonly ?MailboxId $only = null,
        public readonly bool $dryRun = false,
    ) {
    }

    /**
     * The mailboxes of one batch the host keeps (one call of the hook; only the ids asked are taken from its answer).
     * All of them when the hook throws or answers an id that is neither a string nor an integer; integers are read as
     * their string.
     *
     * In a transaction on `$connection` the hook runs in a savepoint: a failure of its own SQL there does not abort the
     * transaction (PostgreSQL). When the hook lost that transaction (a deadlock on MySQL / MariaDB, a closed connection)
     * its failure is rethrown: nothing of the batch was deleted, and nothing can be decided in a transaction that is gone.
     *
     * @param list<string> $mailboxIds
     * @param Connection|null $connection the mailbox connection
     *
     * @return array<string, true> the kept ids
     */
    public function held(array $mailboxIds, ?Connection $connection = null): array
    {
        $asked = array_fill_keys($mailboxIds, true);
        if ($asked === []) {
            return [];
        }

        $ids    = array_values(array_map('strval', array_keys($asked)));
        $nested = $connection?->isTransactionActive() ?? false;

        try {
            $answer = $connection instanceof Connection
                ? SavepointWrites::guard($connection, self::SAVEPOINT, fn (): array => $this->holds->heldMailboxes($ids))
                : $this->holds->heldMailboxes($ids);
        } catch (Throwable $failure) {
            if ($nested && $connection?->isTransactionActive() === false) {
                throw $failure;
            }
            $this->logger?->warning('Mailbox purge hold hook failed; the batch is kept.', ['bundle' => 'NowoMailKitBundle', 'mailboxes' => $ids, 'error' => $failure::class]);

            return $asked;
        }
        $held = [];
        foreach ($answer as $id) {
            if (!is_string($id) && !is_int($id)) {
                $this->logger?->warning('Mailbox purge hold hook answered an id that is neither a string nor an integer; the batch is kept.', ['bundle' => 'NowoMailKitBundle', 'mailboxes' => $ids, 'type' => get_debug_type($id)]);

                return $asked;
            }
            if (isset($asked[(string) $id])) {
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
     * Counts one mailbox that could not be read (2.18.1).
     */
    public function fail(): void
    {
        // @igor-ignore - Per-run counter: the command creates a new run object for each run; it is never a service.
        ++$this->failed;
    }

    /**
     * Mailboxes that could not be read in this run (2.18.1).
     */
    public function failed(): int
    {
        return $this->failed;
    }

    /**
     * Counts one draft whose state could not be read (2.19.0).
     */
    public function unreadable(): void
    {
        // @igor-ignore - Per-run counter: the command creates a new run object for each run; it is never a service.
        ++$this->unread;
    }

    /**
     * Drafts whose state could not be read in this run (2.19.0).
     */
    public function unread(): int
    {
        return $this->unread;
    }

    /**
     * Adds rows of a mailbox a dry run found (2.19.0): due, or kept because of the hook.
     *
     * @param self::DRAFTS|self::LINKS|self::SENDS|self::WRITERS $what
     */
    public function count(string $mailbox, string $what, int $rows, bool $held = false): void
    {
        $counts = $this->mailboxes[$mailbox] ?? ['due' => self::NONE, 'kept' => self::NONE, 'gone' => false];
        $counts[$held ? 'kept' : 'due'][$what] += $rows;
        // @igor-ignore - Per-run counter: the command creates a new run object for each run; it is never a service.
        $this->mailboxes[$mailbox] = $counts;
        if ($held) {
            $this->keep($what, $rows);
        }
    }

    /**
     * Remembers a mailbox a dry run found that the host's directory no longer knows (2.19.0).
     */
    public function goneFromDirectory(string $mailbox): void
    {
        // @igor-ignore - Per-run value: the command creates a new run object for each run; it is never a service.
        $this->mailboxes[$mailbox] = ['gone' => true] + ($this->mailboxes[$mailbox] ?? ['due' => self::NONE, 'kept' => self::NONE]);
    }

    /**
     * What a dry run counted per mailbox, by id (2.19.0). A numeric id is an integer key.
     *
     * @return array<int|string, array{due: array{sends: int, writers: int, links: int, drafts: int}, kept: array{sends: int, writers: int, links: int, drafts: int}, gone: bool}>
     */
    public function preview(): array
    {
        $mailboxes = $this->mailboxes;
        ksort($mailboxes, SORT_STRING);

        return $mailboxes;
    }

    /**
     * Remembers the cut-off of this run's send purge, which counts the writers it keeps, so that the writer retention
     * counts only the others.
     */
    public function sendsPurged(int $before): void
    {
        // @igor-ignore - Per-run value: the command creates a new run object for each run; it is never a service.
        $this->sendsBefore = $before;
    }

    /**
     * The cut-off of this run's send purge (UNIX seconds), null when it did not run.
     */
    public function sendsBefore(): ?int
    {
        return $this->sendsBefore;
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
