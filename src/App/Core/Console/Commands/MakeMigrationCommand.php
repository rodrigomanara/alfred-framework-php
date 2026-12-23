<?php

namespace Albert\App\Core\Console\Commands;

use Albert\App\Core\Console\Scaffold\Scaffolder;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'make:migration', description: 'Create a new migration file in App/migrations')]
class MakeMigrationCommand extends Command
{
    public function __construct(private readonly Scaffolder $scaffolder)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'snake_case description, e.g. add_slug_to_posts');
        $this->addOption('create', null, InputOption::VALUE_REQUIRED, 'Table to create');
        $this->addOption('table', null, InputOption::VALUE_REQUIRED, 'Existing table to alter');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            [$path, $status] = $this->scaffolder->blankMigration(
                (string) $input->getArgument('name'),
                $input->getOption('create'),
                $input->getOption('table')
            );
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }

        if ($status === Scaffolder::EXISTS) {
            $output->writeln("<error>A migration with that name already exists:</error> $path");

            return Command::FAILURE;
        }

        $output->writeln("<info>Migration created:</info> $path");

        return Command::SUCCESS;
    }
}
