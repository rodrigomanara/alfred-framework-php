<?php

namespace Albert\App\Core\Console\Commands;

use Albert\App\Core\Console\Scaffold\Scaffolder;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'make:middleware', description: 'Create a middleware class in App/Http/Middleware')]
class MakeMiddlewareCommand extends Command
{
    public function __construct(private readonly Scaffolder $scaffolder)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'The middleware class name (e.g. RequireApiKey)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            [$path, $status] = $this->scaffolder->middleware((string) $input->getArgument('name'));
        } catch (InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::INVALID;
        }

        if ($status === Scaffolder::EXISTS) {
            $output->writeln("<error>Middleware already exists:</error> $path");

            return Command::FAILURE;
        }

        $output->writeln("<info>Middleware created:</info> $path");

        return Command::SUCCESS;
    }
}
