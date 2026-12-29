<?php

declare(strict_types=1);

namespace Nowo\MailKitBundle\CredentialHealth;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `nowo:mail-kit:health:schema` (2.16.0): prints, or runs with `--force`, the statements that create the missing
 * credential health table or (2.17.0) add the columns a later release added (for hosts without the ORM schema listener
 * or migrations).
 *
 * @author Héctor Franco Aceituno <hectorfranco@nowo.tech>
 * @copyright 2026 Nowo.tech
 */
#[AsCommand(name: self::NAME, description: 'Print (or run with --force) the statements that create or update the credential health table.')]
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
            $output->writeln('The credential health table is up to date.');

            return Command::SUCCESS;
        }
        if ($input->getOption('force') === true) {
            $this->store->execute($sql);
            $output->writeln('Created or updated the credential health table.');

            return Command::SUCCESS;
        }
        foreach ($sql as $statement) {
            $output->writeln($statement . ';');
        }

        return Command::SUCCESS;
    }
}
