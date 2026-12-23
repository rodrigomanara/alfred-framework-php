<?php

namespace Albert\Tests\Security;

use Albert\App\Core\Console\Commands\MakeCrudCommand;
use Albert\App\Core\Console\Commands\MakeMigrationCommand;
use Albert\App\Core\Console\Scaffold\Scaffolder;
use Albert\App\Core\Database\Migrations\Migrator;
use Albert\App\Core\Database\Model;
use Albert\App\Core\GraphQL\GraphQLServer;
use Albert\App\Core\Http\Middleware\ApiMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Router;
use Albert\App\Core\Kernel;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

class SecUser extends Model
{
    protected static string $table = 'users';
    protected static array $fillable = ['name'];
    protected static array $hidden = ['password'];
}

/**
 * Pen-test suite for the query builder, the code generators and the GraphQL
 * endpoint. Each test asserts the SECURE behaviour; a failing test is a finding.
 */
#[Group('security')]
class OrmScaffoldGraphQLSecurityTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, password TEXT, is_admin INTEGER DEFAULT 0)');
        $this->db->insert('users', ['name' => 'alice', 'password' => 'alice-hash', 'is_admin' => 1]);
        $this->db->insert('users', ['name' => 'bob', 'password' => 'bob-hash']);
        Model::setConnection($this->db);
    }

    /** @return array<string, array{callable}> */
    public static function injectionAttempts(): array
    {
        return [
            'operator' => [fn () => SecUser::query()->where('name', '= name OR 1=1 --', 'x')->get()],
            'orderBy column' => [fn () => SecUser::query()->orderBy('(CASE WHEN substr(password,1,1)=\'a\' THEN 1 END)')->get()],
            'orderBy direction' => [fn () => SecUser::query()->orderBy('id', 'ASC, (SELECT 1)')->get()],
            'whereIn column' => [fn () => SecUser::query()->whereIn('1=1) OR (1', [1])->get()],
            'select alias' => [fn () => SecUser::query()->select('password as "x", password')->get()],
            'pluck column' => [fn () => SecUser::query()->pluck('password FROM users --')],
            'bulk update key' => [fn () => SecUser::query()->where('name', 'bob')->update(['is_admin = 1, name' => 'bob'])],
            'with relation name' => [fn () => SecUser::query()->with('delete')->get()],
        ];
    }

    #[DataProvider('injectionAttempts')]
    public function test_query_builder_rejects_injected_identifiers(callable $attempt): void
    {
        try {
            $attempt();
            $this->fail('Untrusted identifier/operator was accepted');
        } catch (\InvalidArgumentException) {
            $this->assertSame(0, (int) $this->db->fetchOne("SELECT is_admin FROM users WHERE name = 'bob'"));
            $this->assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM users'));
        }
    }

    public function test_query_builder_values_are_bound(): void
    {
        $this->assertSame([], SecUser::query()->where('name', 'like', "%' OR '1'='1")->get());
        $this->assertSame([], SecUser::query()->whereIn('name', ["x') OR ('1'='1"])->get());
        $this->assertSame(0, SecUser::query()->where('name', "' OR 1=1 --")->delete());
        $this->assertSame(2, SecUser::count());
    }

    public function test_property_access_cannot_call_arbitrary_methods(): void
    {
        $bob = SecUser::find(2);

        foreach (['delete', 'save', 'refresh', 'query', 'getConnection'] as $name) {
            $this->assertNull($bob->$name);
        }

        $this->assertNotNull(SecUser::find(2), 'a method ran via property access');
    }

    // ------------------------------------------------------------------ scaffolding

    private function sandbox(): string
    {
        $dir = sys_get_temp_dir() . '/albert-pentest-scaffold-' . bin2hex(random_bytes(4));
        mkdir($dir, 0755, true);

        return $dir;
    }

    private function rmrf(string $dir): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function maliciousCrudInput(): array
    {
        return [
            'traversal name' => [['name' => '../../Evil']],
            'code in name' => [['name' => 'X{}system("id");class Y']],
            'code in field name' => [['name' => 'Ok', '--fields' => "a'];system('id');//:string"]],
            'code in field type' => [['name' => 'Ok', '--fields' => "a:string');system('id"]],
            'twig in field name' => [['name' => 'Ok', '--fields' => '{{_self}}:string']],
            'reserved column' => [['name' => 'Ok', '--fields' => 'id:integer']],
        ];
    }

    #[DataProvider('maliciousCrudInput')]
    public function test_make_crud_rejects_malicious_input(array $input): void
    {
        $dir = $this->sandbox();

        try {
            $tester = new CommandTester(new MakeCrudCommand(new Scaffolder($dir)));
            try {
                $tester->execute($input);
            } catch (Throwable) {
                // a rejection is the secure outcome
            }

            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            $this->assertSame(0, iterator_count($files), 'files were generated from malicious input');
            $this->assertFileDoesNotExist(dirname($dir) . '/Evil.php');
        } finally {
            $this->rmrf($dir);
        }
    }

    public function test_make_migration_rejects_malicious_names(): void
    {
        $dir = $this->sandbox();

        try {
            $tester = new CommandTester(new MakeMigrationCommand(new Scaffolder($dir)));
            foreach ([
                ['name' => '../../x'],
                ['name' => 'ok', '--create' => "t'); system('id'); //"],
                ['name' => 'ok', '--table' => 't\');'],
            ] as $input) {
                $tester->execute($input);
            }

            $this->assertSame([], glob($dir . '/migrations/*') ?: []);
        } finally {
            $this->rmrf($dir);
        }
    }

    public function test_migrator_only_loads_well_named_files(): void
    {
        $dir = $this->sandbox();
        file_put_contents($dir . '/evil.php', '<?php file_put_contents(__DIR__ . "/pwned", "x");');
        file_put_contents($dir . '/2026_01_01_000000_x.php.bak', '<?php file_put_contents(__DIR__ . "/pwned", "x");');

        try {
            (new Migrator($this->db, $dir))->migrate();
            $this->assertFileDoesNotExist($dir . '/pwned');
        } finally {
            $this->rmrf($dir);
        }
    }

    // ------------------------------------------------------------------ GraphQL

    private function graphql(string $query, bool $debug = false): array
    {
        $users = null;
        $users = new ObjectType([
            'name' => 'User',
            'fields' => function () use (&$users) {
                return [
                'name' => Type::string(),
                'friends' => ['type' => Type::listOf($users), 'resolve' => fn () => SecUser::all()],
                ];
            },
        ]);
        $schema = new Schema(['query' => new ObjectType([
            'name' => 'Query',
            'fields' => [
                'users' => ['type' => Type::listOf($users), 'resolve' => fn () => SecUser::all()],
                'crash' => ['type' => Type::string(), 'resolve' => fn () => throw new \RuntimeException('SQLSTATE secret at /var/www/db.php')],
            ],
        ])]);

        $kernel = new Kernel();
        $kernel->container()->instance(GraphQLServer::class, new GraphQLServer($schema, $debug, 5, 200));
        $routes = require __DIR__ . '/../../App/routes/api.php';
        $kernel->router()->group('/api', fn (Router $router) => $routes($router), ApiMiddleware::class);

        $response = $kernel->handle(Request::create(
            '/api/graphql',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['query' => $query])
        ));

        return json_decode((string) $response->getContent(), true);
    }

    public function test_graphql_depth_limit(): void
    {
        $deep = '{ users { friends { friends { friends { friends { friends { friends { name } } } } } } } }';
        $result = $this->graphql($deep);

        $this->assertArrayNotHasKey('data', $result, 'deeply nested query executed');
        $this->assertStringContainsString('depth', strtolower($result['errors'][0]['message']));
    }

    public function test_graphql_complexity_limit(): void
    {
        $fields = implode(' ', array_map(fn ($i) => "a$i: users { name }", range(1, 150)));
        $result = $this->graphql("{ $fields }");

        $this->assertArrayNotHasKey('data', $result, 'very wide query executed');
    }

    public function test_graphql_introspection_disabled_in_production(): void
    {
        $result = $this->graphql('{ __schema { types { name fields { name } } } }');

        $this->assertArrayNotHasKey('data', $result);
        $this->assertStringContainsString('introspection', strtolower($result['errors'][0]['message']));
    }

    public function test_graphql_masks_internal_errors(): void
    {
        $result = $this->graphql('{ crash }');
        $json = json_encode($result);

        $this->assertStringNotContainsString('SQLSTATE', (string) $json);
        $this->assertStringNotContainsString('/var/www', (string) $json);
        $this->assertStringNotContainsString('trace', (string) $json);
    }

    public function test_graphql_cannot_reach_hidden_columns(): void
    {
        $result = $this->graphql('{ users { name password } }');

        $this->assertStringNotContainsString('alice-hash', (string) json_encode($result));
    }
}
