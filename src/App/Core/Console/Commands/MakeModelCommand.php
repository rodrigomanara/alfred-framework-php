<?php

namespace Albert\App\Core\Console\Commands;

use Albert\App\Core\Console\Scaffold\Field;
use Albert\App\Core\Console\Scaffold\Scaffolder;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'make:model', description: 'Create a model class (optionally with its migration)')]
class MakeModelCommand extends Command
{
    public function __construct(private readonly Scaffolder $scaffolder)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'The model class name (e.g. BlogPost → table blog_posts)');
        $this->addOption('fields', null, InputOption::VALUE_REQUIRED, 'Columns: "title:string,body:text?,published:boolean" (? = nullable)', '');
        $this->addOption('migration', 'm', InputOption::VALUE_NONE, 'Also create the create-table migration');
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite an existing model file');
        $this->setHelp('Field types: ' . implode(', ', array_keys(Field::TYPES)) . '.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');

        try {
            Scaffolder::assertClassName($name, 'model');
            $fields = Field::parseList((string) $input->getOption('fields'));

            $results = [$this->scaffolder->model($name, $fields, (bool) $input->getOption('force'))];
            if ($input->getOption('migration')) {
                $results[] = $this->scaffolder->createMigration($name, $fields);
            }
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }

        return MakeCrudCommand::report($output, $results);
    }
}
