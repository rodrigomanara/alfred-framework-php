<?php

namespace Albert\App\Core\Console\Commands;

use Albert\App\Core\Database\Migrations\Migrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'migrate', description: 'Run all pending database migrations (App/migrations)')]
class MigrateCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $ran = $this->migrator->migrate(fn (string $name) => $output->writeln("<info>Migrated:</info> $name"));
        } catch (Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        if ($ran === []) {
            $output->writeln('Nothing to migrate.');
        }

        return Command::SUCCESS;
    }
}
