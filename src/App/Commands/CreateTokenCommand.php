<?php

namespace Albert\App\Commands;

use Albert\App\Http\Controllers\AccountController;
use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\TokenRepository;
use DateTimeImmutable;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** bin/console token:create alice@example.com --name=ci --ability=tasks:read --days=30 */
#[AsCommand(name: 'token:create', description: 'Issue an API bearer token for a user')]
class CreateTokenCommand extends Command
{
    public function __construct(private readonly AuthManager $auth, private readonly TokenRepository $tokens)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Owner\'s email address')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Token name', 'cli')
            ->addOption('ability', 'a', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Abilities (default: all of ' . implode(', ', AccountController::ABILITIES) . ')')
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Expire after N days (default: never)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $user = $this->auth->findByEmail((string) $input->getArgument('email'));
        if ($user === null) {
            $output->writeln('<error>No such user.</error>');

            return Command::FAILURE;
        }

        $abilities = $input->getOption('ability') ?: AccountController::ABILITIES;
        $unknown = array_diff($abilities, AccountController::ABILITIES);
        if ($unknown !== []) {
            $output->writeln('<error>Unknown abilities: ' . implode(', ', $unknown) . '</error>');

            return Command::INVALID;
        }

        $days = $input->getOption('days');
        $expires = $days !== null && ctype_digit((string) $days) && (int) $days > 0
            ? new DateTimeImmutable('+' . (int) $days . ' days')
            : null;

        $new = $this->tokens->create($user, (string) $input->getOption('name'), $abilities, $expires);

        $output->writeln('<info>Token created</info> (shown once, store it now):');
        $output->writeln($new['plainText']);

        return Command::SUCCESS;
    }
}
