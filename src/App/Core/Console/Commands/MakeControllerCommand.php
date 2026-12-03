<?php

namespace Albert\App\Core\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'make:controller', description: 'Create a new controller class')]
class MakeControllerCommand extends Command
{
    public function __construct(private readonly string $controllersPath)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'The controller class name (e.g. PostController)');
        $this->addOption(
            'api',
            null,
            InputOption::VALUE_NONE,
            'Create a REST resource controller in Http/Controllers/Api (index/store/show/update/destroy)'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('name');

        // The name becomes both a file path and PHP source: only allow a plain
        // class name, which rules out "../" traversal and code injection.
        if (!preg_match('/^[A-Z][A-Za-z0-9_]*$/D', $name)) {
            $output->writeln(
                "<error>Invalid controller name [$name]. Use a StudlyCase class name, e.g. PostController.</error>"
            );

            return Command::INVALID;
        }

        $api = (bool) $input->getOption('api');
        $path = rtrim($this->controllersPath, '/') . ($api ? '/Api/' : '/') . $name . '.php';

        if (file_exists($path)) {
            $output->writeln("<error>Controller [$name] already exists.</error>");

            return Command::FAILURE;
        }

        $stub = $api ? $this->apiStub($name) : <<<PHP
        <?php

        namespace Albert\\App\\Http\\Controllers;

        use Albert\\App\\Core\\Http\\Request;
        use Albert\\App\\Core\\Http\\Response;

        class {$name}
        {
            public function index(Request \$request): Response
            {
                return new Response('{$name}::index');
            }
        }

        PHP;

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $stub);

        $output->writeln("<info>Controller created:</info> $path");

        return Command::SUCCESS;
    }

    private function apiStub(string $name): string
    {
        return <<<PHP
        <?php

        namespace Albert\\App\\Http\\Controllers\\Api;

        use Albert\\App\\Core\\Http\\Exception\\HttpException;
        use Albert\\App\\Core\\Http\\JsonResponse;
        use Albert\\App\\Core\\Http\\Request;
        use Albert\\App\\Core\\Http\\Validator;

        /**
         * Register in App/routes/api.php:
         *     \$router->resource('/things', {$name}::class);
         */
        class {$name}
        {
            public function index(Request \$request): JsonResponse
            {
                return new JsonResponse(['data' => []]);
            }

            public function store(Request \$request): JsonResponse
            {
                \$data = Validator::validate(\$request->request->all(), [
                    // 'title' => 'required|string|max:200',
                ]);

                return JsonResponse::created(['data' => \$data]);
            }

            public function show(Request \$request): JsonResponse
            {
                \$id = (string) \$request->attributes->get('id');

                throw HttpException::notFound();
            }

            public function update(Request \$request): JsonResponse
            {
                \$id = (string) \$request->attributes->get('id');

                throw HttpException::notFound();
            }

            public function destroy(Request \$request): JsonResponse
            {
                \$id = (string) \$request->attributes->get('id');

                return JsonResponse::noContent();
            }
        }

        PHP;
    }
}
