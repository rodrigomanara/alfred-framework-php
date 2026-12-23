<?php

namespace Albert\Tests\Core;

use Albert\App\Http\Controllers\DemoController;
use Albert\App\Core\Database\Migrations\Migrator;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Kernel;
use Albert\App\Core\Support\AppOverrides;
use Albert\App\Core\View\StaticSiteBuilder;
use Albert\App\Core\View\View;
use Doctrine\DBAL\DriverManager;
use LogicException;
use PHPUnit\Framework\TestCase;

class AppOverridesTest extends TestCase
{
    private string $root;

    private AppOverrides $overrides;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/albert-overrides-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/App', 0777, true);
        mkdir($this->root . '/Custom', 0777, true);
        $this->overrides = new AppOverrides($this->root . '/App', $this->root . '/Custom');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    /** Declares a Custom class at runtime (autoloading only knows the real src/Custom). */
    private function declare(string $relative, string $code): void
    {
        $this->write($relative, "<?php\n" . $code);
        require_once $this->root . '/' . $relative;
    }

    public function test_classes_without_an_override_resolve_to_themselves(): void
    {
        $this->assertSame(Kernel::class, $this->overrides->classFor(Kernel::class));
        $this->assertSame(
            'Albert\\App\\Http\\Controllers\\TaskController',
            $this->overrides->classFor('Albert\\App\\Http\\Controllers\\TaskController')
        );
    }

    public function test_custom_subclass_replaces_the_app_class_through_the_container(): void
    {
        $this->declare('Custom/DemoController.php', <<<'PHP'
            namespace Albert\Custom\Http\Controllers;
            class DemoController extends \Albert\App\Http\Controllers\DemoController
            {
                public function index(\Albert\App\Core\Http\Request $request): \Albert\App\Core\Http\Response
                {
                    return new \Albert\App\Core\Http\Response('custom demo');
                }
            }
            PHP);

        $this->assertSame('Albert\\Custom\\Http\\Controllers\\DemoController', $this->overrides->classFor(DemoController::class));
        $this->assertSame('Albert\\Custom\\Http\\Controllers\\DemoController', $this->overrides->classFor('\\' . DemoController::class));

        $kernel = new Kernel();
        $kernel->container()->instance(View::class, new View($this->root));
        $kernel->container()->setClassResolver(fn (string $class) => $this->overrides->classFor($class));
        $kernel->router()->get('/demo', [DemoController::class, 'index']);

        $this->assertSame('custom demo', $kernel->handle(Request::create('/demo'))->getContent());
    }

    public function test_override_must_extend_the_app_class(): void
    {
        $this->declare('Custom/Post.php', 'namespace Albert\\Custom\\Models; class Post {}');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must extend');
        $this->overrides->classFor('Albert\\App\\Models\\Post');
    }

    public function test_files_and_directories_prefer_custom(): void
    {
        $this->write('App/graphql/schema.php', 'app');
        $this->write('App/routes/web.php', 'app');
        $this->write('Custom/routes/web.php', 'custom');
        mkdir($this->root . '/App/migrations');

        $this->assertSame($this->root . '/App/graphql/schema.php', $this->overrides->file('graphql/schema.php'));
        $this->write('Custom/graphql/schema.php', 'custom');
        $this->assertSame($this->root . '/Custom/graphql/schema.php', $this->overrides->file('graphql/schema.php'));

        $this->assertSame(
            [$this->root . '/Custom/routes/web.php', $this->root . '/App/routes/web.php'],
            $this->overrides->files('routes/web.php')
        );
        $this->assertSame([$this->root . '/App/migrations'], $this->overrides->directories('migrations'));
    }

    public function test_custom_templates_win_and_can_extend_the_original(): void
    {
        $this->write('App/views/page.twig', '<h1>{% block title %}App{% endblock %}</h1>');
        $this->write('App/views/other.twig', 'untouched');
        $this->write('Custom/views/page.twig', "{% extends '@app/page.twig' %}{% block title %}Custom{% endblock %}");

        $view = new View([$this->root . '/Custom/views', $this->root . '/App/views'], false, ['app' => $this->root . '/App/views']);

        $this->assertSame('<h1>Custom</h1>', $view->render('page.twig'));
        $this->assertSame('untouched', $view->render('other.twig'));
    }

    public function test_migrations_merge_and_custom_replaces_same_name(): void
    {
        $migration = fn (string $table) => "<?php return new class extends \\Albert\\App\\Core\\Database\\Migrations\\Migration {
            public function up(\\Albert\\App\\Core\\Database\\Migrations\\Schema \$s): void { \$s->create('{$table}', fn (\$t) => \$t->id()); }
            public function down(\\Albert\\App\\Core\\Database\\Migrations\\Schema \$s): void { \$s->dropIfExists('{$table}'); }
        };";
        $this->write('App/migrations/2026_01_01_000000_first.php', $migration('app_first'));
        $this->write('App/migrations/2026_01_03_000000_third.php', $migration('app_third'));
        $this->write('Custom/migrations/2026_01_01_000000_first.php', $migration('custom_first'));
        $this->write('Custom/migrations/2026_01_02_000000_second.php', $migration('custom_second'));

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $migrator = new Migrator($connection, [$this->root . '/Custom/migrations', $this->root . '/App/migrations']);

        $this->assertSame(
            ['2026_01_01_000000_first', '2026_01_02_000000_second', '2026_01_03_000000_third'],
            $migrator->files()
        );

        $migrator->migrate();
        $tables = $connection->createSchemaManager()->listTableNames();
        $this->assertContains('custom_first', $tables);
        $this->assertNotContains('app_first', $tables);
        $this->assertContains('custom_second', $tables);
        $this->assertContains('app_third', $tables);
    }

    public function test_static_pages_from_both_roots_custom_first(): void
    {
        $this->write('App/views/pages/about.twig', 'app about');
        $this->write('App/views/pages/contact.twig', 'app contact');
        $this->write('Custom/views/pages/about.twig', 'custom about');
        $this->write('Custom/views/pages/extra.twig', 'custom extra');
        $roots = [$this->root . '/Custom/views', $this->root . '/App/views'];
        mkdir($this->root . '/public');

        $builder = new StaticSiteBuilder((new View($roots))->environment(), $roots, $this->root . '/public');

        $this->assertSame(['/about', '/contact', '/extra'], array_column($builder->pages(), 'url'));
        $builder->build();
        $this->assertStringStartsWith('custom about', (string) file_get_contents($this->root . '/public/about.html'));
        $this->assertStringStartsWith('app contact', (string) file_get_contents($this->root . '/public/contact.html'));
    }
}
