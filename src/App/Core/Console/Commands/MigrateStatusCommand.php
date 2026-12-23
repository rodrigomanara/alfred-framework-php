<?php

namespace Albert\App\Core\Console\Commands;

use Albert\App\Core\Database\Migrations\Migrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'migrate:status', description: 'Show which migrations have run')]
class MigrateStatusCommand extends Command
{
    public function __construct(private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rows = array_map(
            fn (array $row) => [$row['migration'], $row['ran'] ? '<info>Ran</info>' : '<comment>Pending</comment>', $row['batch'] ?? ''],
            $this->migrator->status()
        );

        if ($rows === []) {
            $output->writeln('No migrations found.');

            return Command::SUCCESS;
        }

        (new Table($output))->setHeaders(['Migration', 'Status', 'Batch'])->setRows($rows)->render();

        return Command::SUCCESS;
    }
}
