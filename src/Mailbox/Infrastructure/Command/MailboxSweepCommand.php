<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Infrastructure\Command;

use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncEngine;
use Nowo\MailKitBundle\Mailbox\Value\MailboxId;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function get_debug_type;
use function is_string;
use function sprintf;

/**
 * `nowo:mail-kit:mailbox:sweep` (2.5.0): enqueues a sweep of every followed folder of every active delegated mailbox
 * (or of one with `--mailbox`). Schedule it every 5 minutes: a lost notification then costs at most one interval.
 *
 * 2.18.1: a failing mailbox does not stop the others; the command then prints how many failed and exits 1, like
 * `nowo:mail-kit:mailbox:subscriptions`. When the mailbox list, the message bus or the database fails it prints the
 * counts so far and the class of the error, never its message, and exits 1.
 */
#[AsCommand(name: self::NAME, description: 'Enqueue a sweep of the followed folders of the active delegated mailboxes.')]
final class MailboxSweepCommand extends Command
{
    /** Command name. */
    public const NAME = 'nowo:mail-kit:mailbox:sweep';

    /**
     * Wires the command.
     */
    public function __construct(
        private readonly MailboxSyncEngine $engine,
    ) {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this
            ->addOption('mailbox', null, InputOption::VALUE_REQUIRED, 'Only this mailbox id');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = $input->getOption('mailbox');
        if (is_string($id) && $id !== '') {
            try {
                $mailbox = new MailboxId($id);
            } catch (InvalidArgumentException $exception) {
                $output->writeln('<error>' . $exception->getMessage() . '</error>');

                return Command::INVALID;
            }

            try {
                $this->engine->sweep($mailbox);
            } catch (Throwable $failure) {
                $output->writeln(sprintf('<error>Sweep failed: %s</error>', get_debug_type($failure)));

                return $failure instanceof InvalidArgumentException ? Command::INVALID : Command::FAILURE;
            }
            $output->writeln('Sweep enqueued.');

            return Command::SUCCESS;
        }
        $round = $this->engine->sweepRound();
        $output->writeln(sprintf('%d folder sweep(s) enqueued.', $round->done));
        if ($round->failed > 0) {
            $output->writeln(sprintf('<error>%d mailbox(es) failed; see the log.</error>', $round->failed));
        }
        if ($round->general instanceof Throwable) {
            $output->writeln(sprintf('<error>Not every mailbox was reached: %s; see the log.</error>', get_debug_type($round->general)));
        }

        return $round->isComplete() ? Command::SUCCESS : Command::FAILURE;
    }
}
