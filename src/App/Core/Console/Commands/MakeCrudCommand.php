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

/**
 * One command for a whole resource: model + migration + REST controller + HTML
 * controller + Twig views + route registration.
 *
 *     bin/console make:crud Product --fields="name:string,price:decimal,in_stock:boolean,notes:text?"
 *     bin/console migrate
 */
#[AsCommand(
    name: 'make:crud',
    description: 'Generate a model, migration, API + web controllers, views and routes for a resource'
)]
class MakeCrudCommand extends Command
{
    public function __construct(private readonly Scaffolder $scaffolder)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'The model class name (e.g. Product)');
        $this->addOption(
            'fields',
            null,
            InputOption::VALUE_REQUIRED,
            'Columns: "name:string,price:decimal,notes:text?" (? = nullable). Default: name:string',
            'name:string'
        );
        $this->addOption('force', null, InputOption::VALUE_NONE, 'Overwrite existing model/controller/view files');
        $this->addOption('no-routes', null, InputOption::VALUE_NONE, 'Don\'t edit App/routes/*.php; print the routes instead');
        $this->setHelp('Field types: ' . implode(', ', array_keys(Field::TYPES)) . '.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');
        $force = (bool) $input->getOption('force');

        try {
            Scaffolder::assertClassName($name, 'model');
            $fields = Field::parseList((string) $input->getOption('fields'));

            $results = [
                $this->scaffolder->model($name, $fields, $force),
                $this->scaffolder->createMigration($name, $fields),
                $this->scaffolder->apiController($name, $fields, $force),
                $this->scaffolder->webController($name, $force),
                ...$this->scaffolder->views($name, $fields, $force),
            ];
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }

        $status = self::report($output, $results);
        $uri = Scaffolder::uriFor($name);

        if ($input->getOption('no-routes')) {
            foreach ($this->scaffolder->routesSnippets($name) as $file => $snippet) {
                $output->writeln("\nAdd to <comment>App/$file</comment>:\n$snippet");
            }
        } else {
            foreach ($this->scaffolder->routes($name) as [$path, $routeStatus, $snippet]) {
                match ($routeStatus) {
                    Scaffolder::UPDATED => $output->writeln("<info>Routes added:</info> $path"),
                    Scaffolder::EXISTS => $output->writeln("<comment>Routes already registered:</comment> $path"),
                    default => $output->writeln("<comment>Couldn't edit $path automatically; add:</comment>\n$snippet"),
                };
            }
        }

        $output->writeln('');
        $output->writeln('Next: <info>bin/console migrate</info>, then open '
            . "<info>$uri</info> (HTML) or <info>/api$uri</info> (JSON).");

        return $status;
    }

    /**
     * Prints one line per generated file.
     *
     * @param list<array{0: string, 1: string}> $results
     */
    public static function report(OutputInterface $output, array $results): int
    {
        $skipped = false;

        foreach ($results as [$path, $status]) {
            if ($status === Scaffolder::CREATED) {
                $output->writeln("<info>Created:</info> $path");
            } else {
                $skipped = true;
                $output->writeln("<comment>Exists (skipped):</comment> $path");
            }
        }

        if ($skipped) {
            $output->writeln('<comment>Re-run with --force to overwrite existing files (migrations are never overwritten).</comment>');
        }

        return Command::SUCCESS;
    }
}
