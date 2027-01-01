<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\Graph\Inbound\Command;

use Nowo\MailKitBundle\Graph\GraphException;
use Nowo\MailKitBundle\Graph\Inbound\GraphInboundProfilesProviderInterface;
use Nowo\MailKitBundle\Graph\Inbound\GraphSubscriptionManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function in_array;
use function sprintf;
use function trim;

/**
 * `nowo:mail-kit:graph:subscriptions` (1.9): creates or renews the change-notification subscriptions (schedule it at
 * least hourly), or deletes them with `--delete`.
 */
#[AsCommand(name: self::NAME, description: 'Create or renew the Microsoft Graph change-notification subscriptions of the inbound mailboxes.')]
final class GraphSubscriptionsCommand extends Command
{
    /** Command name. */
    public const NAME = 'nowo:mail-kit:graph:subscriptions';

    /**
     * Wires the command.
     */
    public function __construct(
        private readonly GraphSubscriptionManager $subscriptions,
        private readonly GraphInboundProfilesProviderInterface $profiles,
    ) {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this
            ->addOption('mailbox-profile', null, InputOption::VALUE_REQUIRED, 'Only this mailbox profile')
            ->addOption('delete', null, InputOption::VALUE_NONE, 'Delete the subscriptions instead (offboarding a mailbox)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $profile = $input->getOption('mailbox-profile');
        $profile = $profile === null ? null : (string) $profile;
        $delete  = $input->getOption('delete') === true;
        $inbound = $this->profiles->inboundProfiles();
        if ($profile !== null && trim($profile) === '') {
            // An empty value (an unset shell variable in a cron line) must never mean "every profile", least of all with --delete.
            $output->writeln('<error>--mailbox-profile needs a profile name.</error>');

            return Command::INVALID;
        }
        if ($profile !== null && !$delete && !in_array($profile, $inbound, true)) {
            // --delete stays open to any profile: offboarding removes the profile from the inbound list first.
            $output->writeln(sprintf('<error>%s: not an inbound profile.</error>', OutputFormatter::escape($profile)));

            return Command::FAILURE;
        }
        $status = Command::SUCCESS;
        foreach ($profile !== null ? [$profile] : $inbound as $name) {
            try {
                $outcome = $delete
                    ? ($this->subscriptions->delete($name) ? 'deleted' : 'none')
                    : $this->subscriptions->ensure($name);
                $output->writeln(sprintf('%s: %s', $name, $outcome));
            } catch (GraphException $exception) {
                $output->writeln(sprintf('<error>%s: %s</error>', $name, $exception->getMessage()));
                $status = Command::FAILURE;
            } catch (Throwable $failure) {
                // 2.18.1: any other failure (the host application's mailbox provider) does not stop the next profile.
                $output->writeln(sprintf('<error>%s: failed (%s)</error>', $name, $failure::class));
                $status = Command::FAILURE;
            }
        }

        return $status;
    }
}
