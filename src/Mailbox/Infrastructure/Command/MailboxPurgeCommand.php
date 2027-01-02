<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Infrastructure\Command;

use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Contract\MailboxPurgeHoldInterface;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSender;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncOptions;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxPurgeRun;
use Nowo\MailKitBundle\Mailbox\Infrastructure\Store\MailboxStore;
use Nowo\MailKitBundle\Mailbox\Port\NoMailboxPurgeHold;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use function array_sum;
use function is_string;
use function sprintf;

/**
 * `nowo:mail-kit:mailbox:purge` (2.5.0 part 2): deletes the settled send rows (`sent`, `failed`, `unknown`, `released`)
 * older than `mailboxes.send.retention` (default `P7D`). Rows of sends in flight are kept. Schedule it daily. A key
 * reused after its row was purged is sent again: keep the retention longer than your own retries. With `--drafts` it
 * first deletes the drafts those `released` / `failed` rows still name, each only after Graph reads it as a draft
 * (audit ZAV-I4; one Graph call or two per draft); a row whose draft could not be dealt with is kept, so the next run
 * retries it.
 *
 * 2.11.0: the writers of sends made on behalf outlive their send row while the message exists; with
 * `mailboxes.send.writer_retention` set, writers recorded before it are deleted too; with `mailboxes.tracking_policy`,
 * the tracked links older than `tracking.retention`.
 *
 * 2.11.1: the tracked links older than `tracking.retention` are purged whatever the tracking configuration (audit
 * ZGA-L3: after `mailboxes.tracking_policy` or `tracking.enabled` is removed, the rows left are still deleted; nothing
 * happens without the table), and each run warns when `writer_retention` is null while Gmail mailboxes are enabled
 * (audit ZGA-I3: the container-build warning is only in the build log).
 *
 * 2.17.0 (LH-PURGE-HOOKS): the host's {@see MailboxPurgeHoldInterface} is asked once per batch for the batch's mailboxes,
 * inside the unit of work that deletes; the send rows, writers, tracked links and drafts of a kept mailbox stay as they
 * are. The drafts are deleted at the provider, outside a transaction, so the hook is asked again before each one. A hook
 * that throws keeps the whole batch (one warning, ids only). The run prints and logs how many rows it kept
 * (`kept`); the next run asks again.
 *
 * 2.18.1: with `--drafts`, a mailbox the directory cannot answer for no longer ends the run: its rows that still name a
 * draft are kept, everything else is purged, and the command then exits 1 with the number of mailboxes that failed.
 *
 * 2.19.0: `--dry-run` writes nothing, here or at the provider, and prints what would go per mailbox and kind; with
 * `--drafts` it reads each leftover draft (one provider call each) and counts those that are still drafts. `--mailbox`
 * limits the whole run to one mailbox. A malformed, empty or unknown id exits 2 and cleans nothing; unknown means that no
 * MailKit table has a row of it.
 */
#[AsCommand(name: self::NAME, description: 'Delete settled delegated-mailbox send rows older than the retention.')]
final class MailboxPurgeCommand extends Command
{
    /** Command name. */
    public const NAME = 'nowo:mail-kit:mailbox:purge';

    /** Warning printed on every run while `writer_retention` is null and Gmail mailboxes are enabled (2.11.1, audit ZGA-I3). */
    public const WRITER_RETENTION_WARNING = 'Warning: nowo_mail_kit.mailboxes.send.writer_retention is null while Gmail mailboxes are enabled: writers of Gmail sends made on behalf are kept until an erasure or a disconnect. Set a fixed retention such as "P365D".';

    /**
     * @param string $retention `mailboxes.send.retention` (ISO 8601 days / hours)
     * @param string|null $writerRetention `mailboxes.send.writer_retention` (ISO 8601 days / hours), null = kept while the
     *                                     message exists
     * @param string|null $linkRetention `tracking.retention` (the tracked links of mailbox sends live as long as their
     *                                   tracking row; 2.11.1: always set by the bundle), null = not purged
     * @param bool $writerRetentionWarning 2.11.1: `writer_retention` is null while Gmail mailboxes are enabled (warned on
     *                                     every run)
     * @param MailboxPurgeHoldInterface $holds 2.17.0: the host's hold hook (default: keeps nothing)
     */
    public function __construct(
        private readonly MailboxStore $store,
        private readonly string $retention = 'P7D',
        private readonly ?ClockInterface $clock = null,
        private readonly ?MailboxSender $sender = null,
        private readonly ?string $writerRetention = null,
        private readonly ?string $linkRetention = null,
        private readonly bool $writerRetentionWarning = false,
        private readonly MailboxPurgeHoldInterface $holds = new NoMailboxPurgeHold(),
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this
            ->addOption('drafts', null, InputOption::VALUE_NONE, 'First delete the leftover drafts of released / failed sends (read as drafts first)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Delete nothing; print what would be deleted per mailbox (with --drafts one provider read per leftover draft)')
            ->addOption('mailbox', null, InputOption::VALUE_REQUIRED, 'Only this mailbox id');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $only = null;
        $id   = $input->getOption('mailbox');
        if ($id !== null) {
            // An empty value (an unset shell variable) is refused: it must never mean every mailbox.
            try {
                $only = new MailboxId(is_string($id) ? $id : '');
            } catch (InvalidArgumentException $exception) {
                $output->writeln('<error>' . $exception->getMessage() . '</error>');

                return Command::INVALID;
            }
            if (!$this->store->knowsMailbox($only)) {
                $output->writeln('<error>Unknown mailbox: MailKit has no rows for this id; nothing was cleaned.</error>');

                return Command::INVALID;
            }
        }
        if ($this->writerRetentionWarning) {
            $output->writeln('<comment>' . self::WRITER_RETENTION_WARNING . '</comment>');
        }
        // A new run object per run: no hook answer is kept between runs (worker mode).
        $run = new MailboxPurgeRun($this->holds, $this->logger, $only, $input->getOption('dry-run') === true);
        if ($run->dryRun) {
            return $this->preview($input->getOption('drafts') === true, $run, $output);
        }
        $before = ($this->clock ?? new NativeClock())->now()->getTimestamp() - MailboxSyncOptions::seconds($this->retention);
        $counts = ['sends' => 0, 'drafts' => 0, 'writers' => 0, 'links' => 0];
        if ($input->getOption('drafts') === true && $this->sender instanceof MailboxSender) {
            // Rows whose draft could not be dealt with are kept for the next run.
            $counts['drafts'] = $this->sender->purgeOrphanDrafts($before, $run);
            $output->writeln(sprintf('%d leftover draft(s) deleted.', $counts['drafts']));
        }
        $drafts          = $input->getOption('drafts') === true && $this->sender instanceof MailboxSender;
        $counts['sends'] = $this->store->purgeSends($before, 500, $drafts, $run);
        $output->writeln(sprintf('%d send row(s) deleted.', $counts['sends']));
        if ($this->writerRetention !== null) {
            $now               = ($this->clock ?? new NativeClock())->now()->getTimestamp();
            $counts['writers'] = $this->store->purgeWriters($now - MailboxSyncOptions::seconds($this->writerRetention), $run);
            $output->writeln(sprintf('%d writer row(s) deleted.', $counts['writers']));
        }
        if ($this->linkRetention !== null) {
            $now             = ($this->clock ?? new NativeClock())->now()->getTimestamp();
            $counts['links'] = $this->store->purgeTrackedLinks($now - MailboxSyncOptions::seconds($this->linkRetention), 500, $run);
            $output->writeln(sprintf('%d tracked link row(s) deleted.', $counts['links']));
        }
        $output->writeln(sprintf('%d row(s) kept.', $run->kept()));
        $this->logger?->info('Mailbox purge finished.', ['bundle' => 'NowoMailKitBundle', 'deleted' => $counts, 'kept' => $run->kept(), 'kept_by_kind' => $run->keptByKind()]);
        if ($run->failed() > 0) {
            $output->writeln(sprintf('<error>%d mailbox(es) failed; see the log.</error>', $run->failed()));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * The dry run (2.19.0): counts with the conditions of the real run and prints them per mailbox.
     */
    private function preview(bool $drafts, MailboxPurgeRun $run, OutputInterface $output): int
    {
        $now    = ($this->clock ?? new NativeClock())->now()->getTimestamp();
        $before = $now - MailboxSyncOptions::seconds($this->retention);
        if ($drafts) {
            $this->sender?->purgeOrphanDrafts($before, $run);
        }
        $this->store->previewPurge(
            $before,
            $drafts && $this->sender instanceof MailboxSender,
            $this->writerRetention !== null ? $now - MailboxSyncOptions::seconds($this->writerRetention) : null,
            $this->linkRetention !== null ? $now - MailboxSyncOptions::seconds($this->linkRetention) : null,
            $run,
        );

        $output->writeln('Dry run: nothing is deleted.');
        $total = ['sends' => 0, 'writers' => 0, 'links' => 0, 'drafts' => 0];
        foreach ($run->preview() as $mailbox => $counts) {
            if (array_sum($counts['due']) > 0) {
                $output->writeln(sprintf('Mailbox %s: %s.', $mailbox, $this->counted($counts['due'], $drafts)));
            }
            if (array_sum($counts['kept']) > 0) {
                $output->writeln(sprintf('Mailbox %s, kept: %d send row(s), %d row(s) with a draft, %d writer row(s), %d tracked link row(s).', $mailbox, $counts['kept']['sends'], $counts['kept']['drafts'], $counts['kept']['writers'], $counts['kept']['links']));
            }
            if ($counts['gone']) {
                $output->writeln(sprintf('Mailbox %s: the directory no longer knows it; a run with --drafts disconnects it and deletes all its rows.', $mailbox));
            }
            foreach ($counts['due'] as $what => $rows) {
                $total[$what] += $rows;
            }
        }
        $output->writeln(sprintf('Total: %s.', $this->counted($total, $drafts)));
        $output->writeln(sprintf('%d row(s) kept.', $run->kept()));
        if ($run->unread() > 0) {
            $output->writeln(sprintf('%d leftover draft(s) could not be read; not counted.', $run->unread()));
        }
        $this->logger?->info('Mailbox purge dry run finished.', ['bundle' => 'NowoMailKitBundle', 'due' => $total, 'kept' => $run->kept(), 'kept_by_kind' => $run->keptByKind(), 'unreadable' => $run->unread()]);
        if ($run->failed() > 0) {
            $output->writeln(sprintf('<error>%d mailbox(es) failed; see the log.</error>', $run->failed()));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * The counts of one line; without `--drafts` no draft was read, so none is announced.
     *
     * @param array{sends: int, writers: int, links: int, drafts: int} $counts
     */
    private function counted(array $counts, bool $drafts): string
    {
        return sprintf(
            '%d send row(s), %s, %d writer row(s), %d tracked link row(s)',
            $counts['sends'],
            $drafts ? sprintf('%d leftover draft(s)', $counts['drafts']) : 'drafts not read (use --drafts)',
            $counts['writers'],
            $counts['links'],
        );
    }
}
