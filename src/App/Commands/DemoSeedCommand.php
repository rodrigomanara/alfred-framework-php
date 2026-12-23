<?php

namespace Albert\App\Commands;

use Albert\App\Models\Post;
use Albert\App\Models\Task;
use Albert\App\Models\User;
use Albert\App\Core\Auth\AuthManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Seeds the example apps: a demo user (demo@example.com / password123) with a few
 * tasks, and some posts for the REST/GraphQL demos. Idempotent. Refuses to run
 * when APP_DEBUG isn't true, so a well-known password never lands in production.
 */
#[AsCommand(name: 'demo:seed', description: 'Create the demo user, tasks and posts (development only)')]
class DemoSeedCommand extends Command
{
    public const EMAIL = 'demo@example.com';
    public const PASSWORD = 'password123';

    public function __construct(private readonly AuthManager $auth)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (getenv('APP_DEBUG') !== 'true') {
            $output->writeln('<error>demo:seed only runs with APP_DEBUG=true (it creates a user with a public password).</error>');

            return Command::FAILURE;
        }

        $user = $this->auth->findByEmail(self::EMAIL);
        if ($user === null) {
            $user = User::create(['name' => 'Demo User', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
            $output->writeln('<info>Created</info> ' . self::EMAIL . ' / ' . self::PASSWORD);
        } else {
            $output->writeln(self::EMAIL . ' already exists.');
        }

        if (Task::query()->where('user_id', $user->getKey())->count() === 0) {
            $tasks = [
                ['title' => 'Read the README', 'done' => true],
                ['title' => 'Log in at /login', 'done' => true],
                ['title' => 'Create an API token at /account/tokens', 'notes' => 'Then call /api/tasks with it.'],
                ['title' => 'Try the GraphQL panel on /demo', 'due_on' => gmdate('Y-m-d', strtotime('+3 days'))],
            ];
            foreach ($tasks as $data) {
                $task = new Task($data);
                $task->setAttribute('user_id', $user->getKey());
                $task->save();
            }
            $output->writeln('<info>Seeded</info> 4 tasks.');
        }

        if (Post::count() === 0) {
            Post::create(['title' => 'Hello from Albert', 'body' => 'Served by the REST and GraphQL demos.', 'published' => true]);
            Post::create(['title' => 'A draft', 'body' => 'Not published yet.', 'published' => false]);
            $output->writeln('<info>Seeded</info> 2 posts.');
        }

        return Command::SUCCESS;
    }
}
