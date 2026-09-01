<?php

namespace Albert\Core\Console\Commands;

use Albert\Core\Kernel;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;


#[AsCommand(name: 'make:console', description: 'Create a new console class')]
class MakeConsoleCommand extends Command
{
    public function __construct(private readonly string $consolePath , private Kernel $kernel)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'Add the class name');

    }

    private function studly(string $string): string
    {
        $string = str_replace(['-', '_'], ' ', $string);
        $string = ucwords($string);

        return str_replace(' ', '', $string);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $input->getArgument('name');

        $className = $this->studly($name);
        if (!str_ends_with($className, 'Command')) {
            $className .= 'Command';
        }
        $commandName = 'app:' . strtolower(substr($className, 0, -strlen('Command')));

        $path = rtrim($this->consolePath, '/') . '/' . $className . '.php';

        if (file_exists($path)) {
            $output->writeln("<error>Console command [$className] already exists.</error>");

            return Command::FAILURE;
        }

        $stub = <<<PHP
        <?php

        namespace Albert\\App\\Commands;

        use Symfony\\Component\\Console\\Attribute\\AsCommand;
        use Symfony\\Component\\Console\\Command\\Command;
        use Symfony\\Component\\Console\\Input\\InputInterface;
        use Symfony\\Component\\Console\\Output\\OutputInterface;

        #[AsCommand(name: '{$commandName}', description: 'Description of the {$className} command')]
        class {$className} extends Command
        {
            protected function execute(InputInterface \$input, OutputInterface \$output): int
            {
                \$output->writeln('{$className} ran.');

                return Command::SUCCESS;
            }
        }

        PHP;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $stub);

        $output->writeln("<info>Console command created:</info> $path");

        return Command::SUCCESS;
    }
}
