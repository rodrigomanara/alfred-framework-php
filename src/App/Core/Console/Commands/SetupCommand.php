<?php

namespace Albert\App\Core\Console\Commands;

use Albert\App\Core\Database\Migrations\Migrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * First-run setup for a fresh checkout: .env from .env.example, storage/ directory,
 * database migrations. Safe to re-run: it never overwrites an existing .env.
 */
#[AsCommand(name: 'setup', description: 'Prepare a fresh checkout: create .env and storage/, run migrations')]
class SetupCommand extends Command
{
    public function __construct(private readonly string $basePath, private readonly Migrator $migrator)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $env = $this->basePath . '/.env';
        $example = $this->basePath . '/.env.example';

        if (is_file($env)) {
            $output->writeln('<comment>.env exists, left unchanged.</comment>');
        } elseif (is_file($example)) {
            copy($example, $env);
            chmod($env, 0600);
            $output->writeln('<info>Created .env</info> from .env.example (edit it for DB/CORS settings; it takes effect on the next run).');
        }

        $storage = $this->basePath . '/storage';
        if (!is_dir($storage)) {
            mkdir($storage, 0755, true);
            $output->writeln('<info>Created storage/</info>');
        }

        try {
            $ran = $this->migrator->migrate(fn (string $name) => $output->writeln("<info>Migrated:</info> $name"));
        } catch (Throwable $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        if ($ran === []) {
            $output->writeln('Database is up to date.');
        }

        $output->writeln('');
        $output->writeln('Ready. Try <info>bin/console make:crud Product --fields="name:string,price:decimal"</info>');

        return Command::SUCCESS;
    }
}
