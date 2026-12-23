<?php

namespace Albert\App\Core\Console\Scaffold;

use Albert\App\Core\Support\Str;
use InvalidArgumentException;

/**
 * Writes generated application code under App/: models, migrations, API and web
 * controllers, Twig views, middleware, and route registrations. Used by the
 * make:* commands; every method returns [path, status] so commands can report.
 *
 * Inputs end up in PHP source and file paths, so class names and field specs are
 * validated against strict whitelists before anything is written, and existing
 * files are never overwritten unless $force is set.
 */
class Scaffolder
{
    public const CREATED = 'created';
    public const EXISTS = 'exists';
    public const UPDATED = 'updated';
    public const MANUAL = 'manual';

    /** @var (callable(): string) returns the migration timestamp prefix */
    private $clock;

    public function __construct(private readonly string $appPath, ?callable $clock = null)
    {
        $this->clock = $clock ?? fn (): string => date('Y_m_d_His');
    }

    public static function assertClassName(string $name, string $what = 'class'): void
    {
        if (!preg_match('/^[A-Z][A-Za-z0-9]{0,63}$/D', $name)) {
            throw new InvalidArgumentException("Invalid $what name [$name]. Use a StudlyCase class name, e.g. BlogPost.");
        }
    }

    public static function tableFor(string $model): string
    {
        return Str::plural(Str::snake($model));
    }

    public static function uriFor(string $model): string
    {
        return '/' . str_replace('_', '-', self::tableFor($model));
    }

    // ------------------------------------------------------------------ generators

    /**
     * @param list<Field> $fields
     * @return array{0: string, 1: string}
     */
    public function model(string $model, array $fields, bool $force = false): array
    {
        self::assertClassName($model, 'model');

        $fillable = $this->phpList(array_map(fn (Field $f) => $f->name, $fields));
        $casts = [];
        $properties = [' * @property int $id'];

        foreach ($fields as $field) {
            if ($field->cast() !== null) {
                $casts[] = "'{$field->name}' => '{$field->cast()}'";
            }
            $properties[] = sprintf(' * @property %s%s $%s', $this->phpType($field), $field->nullable ? '|null' : '', $field->name);
        }

        $properties[] = ' * @property \DateTimeImmutable|null $created_at';
        $properties[] = ' * @property \DateTimeImmutable|null $updated_at';
        $castsLine = $casts === [] ? '' : "\n    protected static array \$casts = [" . implode(', ', $casts) . "];\n";
        $table = self::tableFor($model);
        $docblock = implode("\n", $properties);

        return $this->write("Models/$model.php", <<<PHP
        <?php

        namespace Albert\\App\\Models;

        use Albert\\App\\Core\\Database\\Model;

        /**
        $docblock
         */
        class $model extends Model
        {
            protected static string \$table = '$table';

            protected static array \$fillable = $fillable;
        $castsLine
            protected static bool \$timestamps = true;
        }

        PHP, $force);
    }

    /**
     * A create-table migration for $model's table.
     *
     * @param list<Field> $fields
     * @return array{0: string, 1: string}
     */
    public function createMigration(string $model, array $fields): array
    {
        self::assertClassName($model, 'model');
        $table = self::tableFor($model);

        $columns = ['            $table->id();'];
        foreach ($fields as $field) {
            $line = "            \$table->{$field->blueprintMethod()}('{$field->name}')";
            if ($field->nullable) {
                $line .= '->setNotnull(false)';
            } elseif ($field->type === 'boolean') {
                $line .= '->setDefault(false)';
            }
            $columns[] = $line . ';';
        }
        $columns[] = '            $table->timestamps();';

        return $this->migration("create_{$table}_table", $this->migrationSource(
            "\$schema->create('$table', function (Blueprint \$table): void {\n" . implode("\n", $columns) . "\n        });",
            "\$schema->dropIfExists('$table');"
        ));
    }

    /**
     * make:migration: blank, create-table (--create) or alter-table (--table) skeleton.
     *
     * @return array{0: string, 1: string}
     */
    public function blankMigration(string $name, ?string $create = null, ?string $table = null): array
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,99}$/D', $name)) {
            throw new InvalidArgumentException("Invalid migration name [$name]. Use snake_case, e.g. add_slug_to_posts.");
        }

        foreach ([$create, $table] as $tableName) {
            if ($tableName !== null && !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $tableName)) {
                throw new InvalidArgumentException("Invalid table name [$tableName].");
            }
        }

        if ($create !== null) {
            $source = $this->migrationSource(
                "\$schema->create('$create', function (Blueprint \$table): void {\n"
                . "            \$table->id();\n            \$table->timestamps();\n        });",
                "\$schema->dropIfExists('$create');"
            );
        } elseif ($table !== null) {
            $source = $this->migrationSource(
                "\$schema->table('$table', function (Blueprint \$table): void {\n"
                . "            // \$table->string('slug')->setNotnull(false);\n        });",
                "\$schema->table('$table', function (Blueprint \$table): void {\n"
                . "            // \$table->dropColumn('slug');\n        });"
            );
        } else {
            $source = $this->migrationSource('//', '//');
        }

        return $this->migration($name, $source);
    }

    /**
     * REST resource controller backed by $model (App/Http/Controllers/Api).
     *
     * @param list<Field> $fields
     * @return array{0: string, 1: string}
     */
    public function apiController(string $model, array $fields, bool $force = false): array
    {
        self::assertClassName($model, 'model');
        $uri = '/api' . self::uriFor($model);
        $rules = $this->rulesArray($fields);

        return $this->write("Http/Controllers/Api/{$model}Controller.php", <<<PHP
        <?php

        namespace Albert\\App\\Http\\Controllers\\Api;

        use Albert\\App\\Models\\{$model};
        use Albert\\App\\Core\\Http\\JsonResponse;
        use Albert\\App\\Core\\Http\\Request;
        use Albert\\App\\Core\\Http\\Response;
        use Albert\\App\\Core\\Http\\Validator;

        /** REST resource for {$model}, registered in App/routes/api.php with \$router->resource(). */
        class {$model}Controller
        {
            private const MAX_PER_PAGE = 100;

            /** GET {$uri}?page=1&per_page=15 */
            public function index(Request \$request): JsonResponse
            {
                \$page = \$request->query->getInt('page', 1);
                \$perPage = min(self::MAX_PER_PAGE, \$request->query->getInt('per_page', 15));
                \$result = {$model}::paginate(\$perPage, \$page);

                return new JsonResponse([
                    'data' => \$result['data'],
                    'meta' => [
                        'page' => \$result['page'],
                        'per_page' => \$result['per_page'],
                        'total' => \$result['total'],
                        'last_page' => \$result['last_page'],
                    ],
                ]);
            }

            /** POST {$uri} */
            public function store(Request \$request): JsonResponse
            {
                \$model = {$model}::create(Validator::validate(\$request->request->all(), self::rules()));

                return JsonResponse::created(['data' => \$model], '{$uri}/' . \$model->id);
            }

            /** GET {$uri}/{id} */
            public function show(Request \$request): JsonResponse
            {
                return new JsonResponse(['data' => \$this->find(\$request)]);
            }

            /** PUT|PATCH {$uri}/{id}: PATCH may send any subset of fields. */
            public function update(Request \$request): JsonResponse
            {
                \$partial = \$request->getRealMethod() === 'PATCH';
                \$model = \$this->find(\$request);
                \$model->update(Validator::validate(\$request->request->all(), self::rules(\$partial)));

                return new JsonResponse(['data' => \$model->refresh()]);
            }

            /** DELETE {$uri}/{id} */
            public function destroy(Request \$request): Response
            {
                \$this->find(\$request)->delete();

                return JsonResponse::noContent();
            }

            /** @return array<string, string> */
            private static function rules(bool \$partial = false): array
            {
                \$rules = {$rules};

                // PATCH: validate only the fields that were sent.
                return \$partial ? array_map(fn (string \$rule) => 'sometimes|' . \$rule, \$rules) : \$rules;
            }

            /** 404 (JSON) when the id doesn't exist. */
            private function find(Request \$request): {$model}
            {
                return {$model}::findOrFail((string) \$request->attributes->get('id'));
            }
        }

        PHP, $force);
    }

    /**
     * HTML controller (index + show) rendering the generated Twig views.
     *
     * @return array{0: string, 1: string}
     */
    public function webController(string $model, bool $force = false): array
    {
        self::assertClassName($model, 'model');
        $dir = self::tableFor($model);
        $uri = self::uriFor($model);

        return $this->write("Http/Controllers/{$model}Controller.php", <<<PHP
        <?php

        namespace Albert\\App\\Http\\Controllers;

        use Albert\\App\\Models\\{$model};
        use Albert\\App\\Core\\Http\\Request;
        use Albert\\App\\Core\\Http\\Response;
        use Albert\\App\\Core\\View\\View;

        /** HTML pages for {$model}: {$uri} and {$uri}/{id}. Writes go through the JSON API. */
        readonly class {$model}Controller
        {
            public function __construct(private View \$view)
            {
            }

            /** GET {$uri}?page=1 */
            public function index(Request \$request): Response
            {
                \$result = {$model}::paginate(15, \$request->query->getInt('page', 1));

                return \$this->html('{$dir}/index.twig', ['items' => \$result['data'], 'pagination' => \$result]);
            }

            /** GET {$uri}/{id} */
            public function show(Request \$request): Response
            {
                \$item = {$model}::findOrFail((string) \$request->attributes->get('id'));

                return \$this->html('{$dir}/show.twig', ['item' => \$item]);
            }

            private function html(string \$template, array \$data): Response
            {
                \$body = \$this->view->render(\$template, \$data + ['page' => ['url' => '{$uri}']]);

                return new Response(\$body, Response::HTTP_OK, ['Content-Type' => 'text/html; charset=UTF-8']);
            }
        }

        PHP, $force);
    }

    /**
     * index.twig + show.twig under resources/views/<table>/.
     *
     * @param list<Field> $fields
     * @return list<array{0: string, 1: string}>
     */
    public function views(string $model, array $fields, bool $force = false): array
    {
        self::assertClassName($model, 'model');
        $dir = self::tableFor($model);
        $uri = self::uriFor($model);
        $title = Str::plural(ucfirst(str_replace('_', ' ', Str::snake($model))));
        $singular = ucfirst(str_replace('_', ' ', Str::snake($model)));

        $listed = array_slice(array_values(array_filter($fields, fn (Field $f) => $f->listable())), 0, 5);
        $headers = implode('', array_map(fn (Field $f) => "<th>{$f->label()}</th>", $listed));
        $cells = implode('', array_map(fn (Field $f) => '<td>' . $this->twigValue($f) . '</td>', $listed));

        $rows = '';
        foreach ($fields as $field) {
            $rows .= "        <dt>{$field->label()}</dt>\n        <dd>" . $this->twigValue($field) . "</dd>\n";
        }

        $index = <<<TWIG
        {% extends 'layouts/base.twig' %}

        {% block title %}{$title}{% endblock %}

        {% block content %}
            <h1>{$title}</h1>

            {% if items is empty %}
                <p>No {$title} yet. Create one with <code>POST /api{$uri}</code>.</p>
            {% else %}
                <table>
                    <thead><tr><th>ID</th>{$headers}</tr></thead>
                    <tbody>
                    {% for item in items %}
                        <tr><td><a href="{$uri}/{{ item.id }}">{{ item.id }}</a></td>{$cells}</tr>
                    {% endfor %}
                    </tbody>
                </table>

                <nav aria-label="Pagination">
                    {% if pagination.page > 1 %}<a href="?page={{ pagination.page - 1 }}">Previous</a>{% endif %}
                    Page {{ pagination.page }} of {{ pagination.last_page }}
                    {% if pagination.page < pagination.last_page %}<a href="?page={{ pagination.page + 1 }}">Next</a>{% endif %}
                </nav>
            {% endif %}
        {% endblock %}

        TWIG;

        $show = <<<TWIG
        {% extends 'layouts/base.twig' %}

        {% block title %}{$singular} #{{ item.id }}{% endblock %}

        {% block content %}
            <p><a href="{$uri}">&larr; All {$title}</a></p>
            <h1>{$singular} #{{ item.id }}</h1>

            <dl>
        {$rows}        <dt>Created</dt>
                <dd>{{ item.created_at ? item.created_at|date('Y-m-d H:i') : '—' }}</dd>
            </dl>
        {% endblock %}

        TWIG;

        return [
            $this->write("resources/views/$dir/index.twig", $index, $force),
            $this->write("resources/views/$dir/show.twig", $show, $force),
        ];
    }

    /**
     * Implements MiddlewareInterface in App/Http/Middleware.
     *
     * @return array{0: string, 1: string}
     */
    public function middleware(string $name, bool $force = false): array
    {
        self::assertClassName($name, 'middleware');

        return $this->write("Http/Middleware/$name.php", <<<PHP
        <?php

        namespace Albert\\App\\Http\\Middleware;

        use Albert\\App\\Core\\Http\\MiddlewareInterface;
        use Albert\\App\\Core\\Http\\Request;
        use Albert\\App\\Core\\Http\\Response;
        use Closure;

        /**
         * Register globally with \$kernel->pushMiddleware({$name}::class) in bootstrap-low-level.php,
         * or per route: \$router->get('/x', ...)->middleware({$name}::class).
         */
        class {$name} implements MiddlewareInterface
        {
            public function handle(Request \$request, Closure \$next): Response
            {
                // Before the controller: inspect \$request, or return a Response early to stop here.

                \$response = \$next(\$request);

                // After the controller: adjust \$response (headers, ...).

                return \$response;
            }
        }

        PHP, $force);
    }

    /**
     * Registers $model's routes in App/routes/web.php (index/show) and api.php (resource).
     *
     * @return list<array{0: string, 1: string, 2: string}> [path, status, snippet]
     */
    public function routes(string $model): array
    {
        $results = [];
        foreach ($this->routeDefinitions($model) as $file => [$class, $lines]) {
            $results[] = $this->registerRoutes($file, $class, $lines);
        }

        return $results;
    }

    /** @return array<string, string> routes file => code to paste */
    public function routesSnippets(string $model): array
    {
        $snippets = [];
        foreach ($this->routeDefinitions($model) as $file => [$class, $lines]) {
            $snippets[$file] = "use $class;\n\n" . implode("\n", $lines);
        }

        return $snippets;
    }

    /** @return array<string, array{0: string, 1: list<string>}> routes file => [controller class, route lines] */
    private function routeDefinitions(string $model): array
    {
        self::assertClassName($model, 'model');
        $uri = self::uriFor($model);
        $name = str_replace('_', '-', self::tableFor($model));

        return [
            'routes/web.php' => [
                "Albert\\App\\Http\\Controllers\\{$model}Controller",
                [
                    "\$router->get('$uri', [{$model}Controller::class, 'index'], '$name.index');",
                    "\$router->get('$uri/{id}', [{$model}Controller::class, 'show'], '$name.show');",
                ],
            ],
            'routes/api.php' => [
                "Albert\\App\\Http\\Controllers\\Api\\{$model}Controller",
                ["\$router->resource('$uri', {$model}Controller::class);"],
            ],
        ];
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Adds a `use` import + route lines inside the routes file's closure. Falls back
     * to MANUAL (the caller prints the snippet) when the file doesn't have the
     * expected `return function (Router $router): void { ... };` shape.
     *
     * @param list<string> $lines
     * @return array{0: string, 1: string, 2: string}
     */
    private function registerRoutes(string $relative, string $class, array $lines): array
    {
        $path = $this->appPath . '/' . $relative;
        $short = Str::classBasename($class);
        $snippet = "use $class;\n\n" . implode("\n", $lines);
        $source = is_file($path) ? (string) file_get_contents($path) : '';

        if (str_contains($source, "$short::class") && str_contains($source, $class)) {
            return [$path, self::EXISTS, $snippet];
        }

        $close = strrpos($source, '};');
        if ($close === false || !preg_match_all('/^use [^;\n]+;[ \t]*$/m', $source, $uses, PREG_OFFSET_CAPTURE)) {
            return [$path, self::MANUAL, $snippet];
        }

        $body = '';
        foreach ($lines as $line) {
            $body .= "    $line\n";
        }
        $updated = rtrim(substr($source, 0, $close)) . "\n\n" . $body . substr($source, $close);

        if (!str_contains($source, "use $class;")) {
            $lastUse = end($uses[0]);
            $insertAt = $lastUse[1] + strlen($lastUse[0]);
            $updated = substr($updated, 0, $insertAt) . "\nuse $class;" . substr($updated, $insertAt);
        }

        file_put_contents($path, $updated);

        return [$path, self::UPDATED, $snippet];
    }

    /** @return array{0: string, 1: string} */
    private function migration(string $name, string $source): array
    {
        $dir = $this->appPath . '/migrations';

        foreach (glob($dir . '/*.php') ?: [] as $existing) {
            if (str_ends_with(basename($existing, '.php'), '_' . $name)) {
                return [$existing, self::EXISTS];
            }
        }

        return $this->write('migrations/' . ($this->clock)() . '_' . $name . '.php', $source, false);
    }

    private function migrationSource(string $up, string $down): string
    {
        return <<<PHP
        <?php

        use Albert\\App\\Core\\Database\\Migrations\\Blueprint;
        use Albert\\App\\Core\\Database\\Migrations\\Migration;
        use Albert\\App\\Core\\Database\\Migrations\\Schema;

        return new class extends Migration {
            public function up(Schema \$schema): void
            {
                $up
            }

            public function down(Schema \$schema): void
            {
                $down
            }
        };

        PHP;
    }

    /** @return array{0: string, 1: string} */
    private function write(string $relative, string $contents, bool $force): array
    {
        $path = $this->appPath . '/' . $relative;

        if (file_exists($path) && !$force) {
            return [$path, self::EXISTS];
        }

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $contents);

        return [$path, self::CREATED];
    }

    /** @param list<Field> $fields */
    private function rulesArray(array $fields): string
    {
        if ($fields === []) {
            return '[]';
        }

        $lines = array_map(fn (Field $f) => "            '{$f->name}' => '{$f->rules()}',", $fields);

        return "[\n" . implode("\n", $lines) . "\n        ]";
    }

    /** @param list<string> $items */
    private function phpList(array $items): string
    {
        return '[' . implode(', ', array_map(fn (string $item) => "'$item'", $items)) . ']';
    }

    private function phpType(Field $field): string
    {
        return match ($field->cast()) {
            'int' => 'int',
            'float' => 'float',
            'bool' => 'bool',
            'json' => 'array',
            'datetime' => '\DateTimeImmutable',
            default => 'string',
        };
    }

    private function twigValue(Field $field): string
    {
        return match ($field->type) {
            'boolean' => "{{ item.{$field->name} ? 'Yes' : 'No' }}",
            'datetime' => "{{ item.{$field->name} ? item.{$field->name}|date('Y-m-d H:i') : '—' }}",
            'json' => "<pre>{{ item.{$field->name}|json_encode(constant('JSON_PRETTY_PRINT')) }}</pre>",
            default => "{{ item.{$field->name} }}",
        };
    }
}
