<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `nowo:mail-kit:health:schema` (2.16.0): prints, or creates with `--force`, the missing credential health table (for
 * hosts without the ORM schema listener or migrations).
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
#[AsCommand(name: self::NAME, description: 'Print (or create with --force) the missing credential health table.')]
final class CredentialHealthSchemaCommand extends Command
{
    /** Command name. */
    public const NAME = 'nowo:mail-kit:health:schema';

    /**
     * Wires the command.
     */
    public function __construct(
        private readonly CredentialHealthStore $store,
    ) {
        parent::__construct(self::NAME);
    }

    protected function configure(): void
    {
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Run the statements');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $sql = $this->store->missingTableSql();
        if ($sql === []) {
            $output->writeln('The credential health table exists.');

            return Command::SUCCESS;
        }
        if ($input->getOption('force') === true) {
            $this->store->execute($sql);
            $output->writeln('Created the credential health table.');

            return Command::SUCCESS;
        }
        foreach ($sql as $statement) {
            $output->writeln($statement . ';');
        }

        return Command::SUCCESS;
    }
}
