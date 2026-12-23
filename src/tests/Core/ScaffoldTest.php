<?php

namespace Albert\Tests\Core;

use Albert\App\Core\Console\Commands\MakeCrudCommand;
use Albert\App\Core\Console\Commands\MakeMiddlewareCommand;
use Albert\App\Core\Console\Commands\MakeMigrationCommand;
use Albert\App\Core\Console\Commands\MakeModelCommand;
use Albert\App\Core\Console\Scaffold\Field;
use Albert\App\Core\Console\Scaffold\Scaffolder;
use Albert\App\Core\Database\Migrations\Migrator;
use Albert\App\Core\Database\Model;
use Albert\App\Core\Http\Middleware\ApiMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Router;
use Albert\App\Core\Kernel;
use Albert\App\Core\View\View;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class ScaffoldTest extends TestCase
{
    private string $app;

    private Scaffolder $scaffolder;

    protected function setUp(): void
    {
        $this->app = sys_get_temp_dir() . '/albert-scaffold-' . bin2hex(random_bytes(4));
        mkdir($this->app . '/routes', 0755, true);
        mkdir($this->app . '/resources/views/layouts', 0755, true);
        copy(__DIR__ . '/../../App/routes/web.php', $this->app . '/routes/web.php');
        copy(__DIR__ . '/../../App/routes/api.php', $this->app . '/routes/api.php');
        copy(__DIR__ . '/../../App/resources/views/layouts/base.twig', $this->app . '/resources/views/layouts/base.twig');

        $seconds = 0;
        $this->scaffolder = new Scaffolder($this->app, function () use (&$seconds): string {
            return '2026_12_02_' . sprintf('%06d', $seconds++);
        });
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->app, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->app);
    }

    private function lint(string $path): void
    {
        exec('php -l ' . escapeshellarg($path) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_field_parsing(): void
    {
        $fields = Field::parseList('title:string, body:text?, published:boolean,count');

        $this->assertSame(['title', 'body', 'published', 'count'], array_map(fn ($f) => $f->name, $fields));
        $this->assertTrue($fields[1]->nullable);
        $this->assertSame('string', $fields[3]->type);
        $this->assertSame('required|string|max:255', $fields[0]->rules());
        $this->assertSame('nullable|string|max:65535', $fields[1]->rules());
        $this->assertSame('sometimes|boolean', $fields[2]->rules());
        $this->assertSame('sometimes|required|string|max:255', $fields[0]->rules(true));
    }

    public function test_make_crud_generates_a_working_resource(): void
    {
        $tester = new CommandTester(new MakeCrudCommand($this->scaffolder));
        $code = $tester->execute([
            'name' => 'Gadget',
            '--fields' => 'name:string,price:decimal,in_stock:boolean,notes:text?,released_at:datetime?,specs:json?',
        ]);

        $this->assertSame(Command::SUCCESS, $code, $tester->getDisplay());

        $files = [
            'Models/Gadget.php',
            'migrations/2026_12_02_000000_create_gadgets_table.php',
            'Http/Controllers/Api/GadgetController.php',
            'Http/Controllers/GadgetController.php',
            'routes/web.php',
            'routes/api.php',
        ];
        foreach ($files as $file) {
            $this->assertFileExists($this->app . '/' . $file);
            $this->lint($this->app . '/' . $file);
        }
        $this->assertFileExists($this->app . '/resources/views/gadgets/index.twig');
        $this->assertFileExists($this->app . '/resources/views/gadgets/show.twig');

        // Run it for real: migrate, register routes, exercise API + HTML.
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        Model::setConnection($db);
        (new Migrator($db, $this->app . '/migrations'))->migrate();

        require_once $this->app . '/Models/Gadget.php';
        require_once $this->app . '/Http/Controllers/Api/GadgetController.php';
        require_once $this->app . '/Http/Controllers/GadgetController.php';

        $kernel = new Kernel();
        $kernel->container()->instance(View::class, new View($this->app . '/resources/views'));
        (require $this->app . '/routes/web.php')($kernel->router());
        $api = require $this->app . '/routes/api.php';
        $kernel->router()->group('/api', fn (Router $router) => $api($router), ApiMiddleware::class);

        $json = fn (string $method, string $uri, ?array $body = null) => $kernel->handle(Request::create(
            $uri,
            $method,
            [],
            [],
            [],
            $body === null ? [] : ['CONTENT_TYPE' => 'application/json'],
            $body === null ? null : json_encode($body)
        ));

        $invalid = $json('POST', '/api/gadgets', ['price' => 'cheap']);
        $this->assertSame(422, $invalid->getStatusCode());

        $created = $json('POST', '/api/gadgets', [
            'name' => '<b>Widget</b>',
            'price' => 9.5,
            'in_stock' => true,
            'released_at' => '2026-01-02T03:04:05Z',
            'specs' => ['color' => 'red'],
        ]);
        $this->assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $data = json_decode((string) $created->getContent(), true)['data'];
        $this->assertSame('/api/gadgets/' . $data['id'], $created->headers->get('Location'));
        $this->assertTrue($data['in_stock']);
        $this->assertSame(['color' => 'red'], $data['specs']);
        $this->assertSame('2026-01-02T03:04:05+00:00', $data['released_at']);

        $patched = $json('PATCH', '/api/gadgets/' . $data['id'], ['in_stock' => false]);
        $this->assertSame(200, $patched->getStatusCode());
        $this->assertFalse(json_decode((string) $patched->getContent(), true)['data']['in_stock']);
        $this->assertSame('<b>Widget</b>', json_decode((string) $patched->getContent(), true)['data']['name']);

        $index = $kernel->handle(Request::create('/gadgets'));
        $this->assertSame(200, $index->getStatusCode());
        $this->assertStringContainsString('&lt;b&gt;Widget&lt;/b&gt;', (string) $index->getContent(), 'output is escaped');
        $this->assertStringNotContainsString('<b>Widget</b>', (string) $index->getContent());

        $show = $kernel->handle(Request::create('/gadgets/' . $data['id']));
        $this->assertSame(200, $show->getStatusCode());
        $this->assertStringContainsString('2026-01-02 03:04', (string) $show->getContent());

        $this->assertSame(404, $kernel->handle(Request::create('/gadgets/999'))->getStatusCode());
        $missing = $json('GET', '/api/gadgets/999');
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertStringContainsString('Gadget not found.', (string) $missing->getContent());

        $this->assertSame(204, $json('DELETE', '/api/gadgets/' . $data['id'])->getStatusCode());
    }

    public function test_make_crud_is_idempotent(): void
    {
        $tester = new CommandTester(new MakeCrudCommand($this->scaffolder));
        $tester->execute(['name' => 'Gizmo']);
        $web = file_get_contents($this->app . '/routes/web.php');

        $tester->execute(['name' => 'Gizmo']);
        $this->assertStringContainsString('Exists (skipped)', $tester->getDisplay());
        $this->assertStringContainsString('Routes already registered', $tester->getDisplay());
        $this->assertSame($web, file_get_contents($this->app . '/routes/web.php'));
        $this->assertCount(1, glob($this->app . '/migrations/*create_gizmos_table.php'));
    }

    public function test_no_routes_prints_snippets_instead(): void
    {
        $before = file_get_contents($this->app . '/routes/api.php');
        $tester = new CommandTester(new MakeCrudCommand($this->scaffolder));
        $tester->execute(['name' => 'Gizmo', '--no-routes' => true]);

        $this->assertSame($before, file_get_contents($this->app . '/routes/api.php'));
        $this->assertStringContainsString("\$router->resource('/gizmos', GizmoController::class);", $tester->getDisplay());
    }

    public function test_make_model_with_migration(): void
    {
        $tester = new CommandTester(new MakeModelCommand($this->scaffolder));
        $this->assertSame(0, $tester->execute(['name' => 'BlogPost', '--fields' => 'title,score:float', '-m' => true]));

        $model = file_get_contents($this->app . '/Models/BlogPost.php');
        $this->assertStringContainsString("protected static string \$table = 'blog_posts';", $model);
        $this->assertStringContainsString("protected static array \$fillable = ['title', 'score'];", $model);
        $this->assertStringContainsString("'score' => 'float'", $model);
        $this->lint($this->app . '/Models/BlogPost.php');
        $this->assertCount(1, glob($this->app . '/migrations/*_create_blog_posts_table.php'));
    }

    public function test_make_migration_variants_lint(): void
    {
        $tester = new CommandTester(new MakeMigrationCommand($this->scaffolder));
        $tester->execute(['name' => 'create_things', '--create' => 'things']);
        $tester->execute(['name' => 'add_slug_to_things', '--table' => 'things']);
        $tester->execute(['name' => 'backfill']);

        $files = glob($this->app . '/migrations/*.php');
        $this->assertCount(3, $files);
        array_map(fn ($f) => $this->lint($f), $files);

        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'backfill']), 'duplicate name refused');
    }

    public function test_make_middleware_lints(): void
    {
        $tester = new CommandTester(new MakeMiddlewareCommand($this->scaffolder));
        $this->assertSame(0, $tester->execute(['name' => 'RequireApiKey']));
        $this->lint($this->app . '/Http/Middleware/RequireApiKey.php');
    }
}
