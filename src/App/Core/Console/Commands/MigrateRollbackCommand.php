<?php

namespace Albert\App\Core\Console\Commands;

use Albert\App\Core\Database\Migrations\Migrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'migrate:rollback', description: 'Revert the last batch of migrations')]
class MigrateRollbackCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('step', null, InputOption::VALUE_REQUIRED, 'Number of batches to revert', '1');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $steps = filter_var($input->getOption('step'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($steps === false) {
            $output->writeln('<error>--step must be a positive integer.</error>');

            return Command::INVALID;
        }

        try {
            $names = $this->migrator->rollback($steps, fn (string $name) => $output->writeln("<info>Rolled back:</info> $name"));
        } catch (Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        if ($names === []) {
            $output->writeln('Nothing to roll back.');
        }

        return Command::SUCCESS;
    }
}
