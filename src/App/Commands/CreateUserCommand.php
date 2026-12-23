<?php

namespace Albert\App\Commands;

use Albert\App\Models\User;
use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\Hasher;
use Albert\App\Core\Http\Exception\ValidationException;
use Albert\App\Core\Http\Validator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * bin/console user:create alice@example.com --name=Alice [--admin]
 * The password is prompted for (hidden), never taken as an argument: arguments
 * end up in shell history and `ps` output.
 */
#[AsCommand(name: 'user:create', description: 'Create a user account (prompts for the password)')]
class CreateUserCommand extends Command
{
    public function __construct(private readonly AuthManager $auth)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Email address')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name')
            ->addOption('admin', null, InputOption::VALUE_NONE, 'Grant the "admin" ability');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = (string) $input->getArgument('email');
        $name = (string) ($input->getOption('name') ?: strstr($email, '@', true));

        $question = (new Question('Password (min 8 characters): '))->setHidden(true)->setHiddenFallback(false);
        /** @var QuestionHelper $helper */
        $helper = $this->getHelper('question');
        $password = (string) $helper->ask($input, $output, $question);

        try {
            $data = Validator::validate(['name' => $name, 'email' => $email, 'password' => $password], [
                'name' => 'required|string|max:100',
                'email' => 'required|email|max:254',
                'password' => 'required|string|min:8|max:' . Hasher::MAX_BYTES,
            ]);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                $output->writeln('<error>' . implode(' ', $messages) . '</error>');
            }

            return Command::INVALID;
        }

        if ($this->auth->findByEmail($email) !== null) {
            $output->writeln("<error>A user with email {$email} already exists.</error>");

            return Command::FAILURE;
        }

        $user = User::create($data);
        if ($input->getOption('admin')) {
            $user->setAttribute('is_admin', true);
            $user->save();
        }

        $output->writeln("<info>Created user #{$user->id}</info> {$user->email}" . ($input->getOption('admin') ? ' (admin)' : ''));

        return Command::SUCCESS;
    }
}
