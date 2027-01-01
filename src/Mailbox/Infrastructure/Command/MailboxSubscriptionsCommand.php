<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Mailbox\Infrastructure\Command;

use InvalidArgumentException;
use Nowo\MailKitBundle\Mailbox\Engine\MailboxSyncEngine;
use Nowo\MailKitBundle\Mailbox\Exception\MailboxException;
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
 * `nowo:mail-kit:mailbox:subscriptions` (2.5.0): re-checks the account and creates / renews the change-notification
 * subscriptions of every active delegated mailbox (or of one with `--mailbox`). Schedule it hourly; a grant failure
 * pauses that mailbox, a transient failure is retried at the next run.
 *
 * 2.18.1: when the mailbox list or the database fails it prints the counts so far and the class of the error, never its
 * message, and exits 1.
 */
#[AsCommand(name: self::NAME, description: 'Create or renew the change-notification subscriptions of the active delegated mailboxes.')]
final class MailboxSubscriptionsCommand extends Command
{
    /** Command name. */
    public const NAME = 'nowo:mail-kit:mailbox:subscriptions';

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
                $this->engine->renew($mailbox);
            } catch (MailboxException $exception) {
                $output->writeln('<error>' . $exception->getMessage() . '</error>');

                return Command::FAILURE;
            } catch (Throwable $failure) {
                $output->writeln(sprintf('<error>Subscriptions not checked: %s</error>', get_debug_type($failure)));

                return $failure instanceof InvalidArgumentException ? Command::INVALID : Command::FAILURE;
            }
            $output->writeln('Subscriptions checked.');

            return Command::SUCCESS;
        }
        $round = $this->engine->renewRound();
        if ($round->isComplete()) {
            $output->writeln('Subscriptions checked.');

            return Command::SUCCESS;
        }
        $output->writeln(sprintf('Subscriptions of %d mailbox(es) checked.', $round->done));
        if ($round->failed > 0) {
            $output->writeln(sprintf('<error>%d mailbox(es) failed; see the log.</error>', $round->failed));
        }
        if ($round->general instanceof Throwable) {
            $output->writeln(sprintf('<error>Not every mailbox was reached: %s; see the log.</error>', get_debug_type($round->general)));
        }

        return Command::FAILURE;
    }
}
