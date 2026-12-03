# Albert Framework

A small, modern PHP 8.3+ web framework (Composer package `albert/framework`, working title "Nexus" in the design docs). It provides a DI container, an event dispatcher, a router with a middleware pipeline, an Active Record ORM with relationships and migrations on Doctrine DBAL, a REST + GraphQL API layer, Twig views, a Symfony Console CLI with code generators, sessions + authentication + authorization, and a built-in security layer. It ships an example task app and an interactive demo page.

> **Status: early MVP.** There is no packaging yet. See [`src/todo.md`](src/todo.md) for what is done and what is still open.

## Features

- **DI container** (PSR-11): `bind()`, `singleton()`, `instance()` and reflection-based constructor autowiring.
- **Router**: `get/post/put/patch/delete` routes with `{param}` segments, named routes and per-route middleware.
- **Middleware pipeline**: onion-style, with global and route-level middleware (instances or container-resolvable class names).
- **Database**: Doctrine DBAL connection. It uses SQLite with no configuration and switches to MySQL or Postgres through env vars. `Model` is an Active Record ORM: fluent query builder, `hasOne`/`hasMany`/`belongsTo`/`belongsToMany` relationships with eager loading, attribute casts, timestamps and dirty tracking. Migrations version the schema.
- **APIs**: REST resources (`Router::resource()`, JSON errors, validation) and a GraphQL endpoint (`POST /api/graphql`, webonyx/graphql-php) with depth/complexity limits.
- **Views**: Twig templates, plus pre-rendered static pages.
- **CLI**: `setup`, `migrate` (+ `:rollback`, `:status`), `make:crud` (model + migration + API/web controllers + views + routes in one go), `make:model`, `make:migration`, `make:controller`, `make:middleware`, `make:console`, `route:list`, `static:build`. Any command you put in `App/Commands/` is registered automatically.
- **Auth**: server-side sessions with flash data, CSRF protection, session login (register/login/logout), API bearer tokens with abilities, a `Gate` with policies, failed-login throttling.
- **Examples**: a per-user task app (HTML forms at `/tasks`, token API at `/api/tasks`) and an interactive feature tour at `/demo`.
- **Security**: security headers (CSP, HSTS, `X-Frame-Options`, and others) and a server-side brute-force/flood guard that returns `429` with `Retry-After`.
- **Events**: `kernel.handling`, `kernel.handled` and `kernel.exception` hooks around every request.

## Requirements

- PHP 8.3+ (the Docker FPM image uses 8.5) with `pdo_sqlite`, or `pdo_mysql`/`pdo_pgsql` for those databases
- Composer 2
- Docker, optional, for the bundled nginx + PHP-FPM stack

## Getting started

```bash
cd src
composer install
php bin/console setup   # creates .env + storage/ and runs the migrations
```

### Run with Docker Compose

From the repository root:

```bash
docker-compose up --build
```

The app is served at <http://localhost:8080>. nginx only mounts `src/public/`, and PHP-FPM gets the rest of `src/`.

PHP-FPM runs up to 50 workers by default (`docker/php-fpm-pool.conf`), so up to 50 requests can execute at once. Each worker uses about 20–25 MB. To change the pool size without rebuilding, set it in the shell or in a repo-root `.env`:

```bash
FPM_MAX_CHILDREN=80 docker compose up -d
```

The other settings you can change the same way are `FPM_START_SERVERS`, `FPM_MIN_SPARE_SERVERS`, `FPM_MAX_SPARE_SERVERS` and `FPM_MAX_REQUESTS`. To measure the effect, run `composer loadtest` from `src/`. It profiles each layer of a request, sweeps concurrency, and reports where the bottleneck is. Pass `-w "20 50 80"` to compare pool sizes.

### Run with PHP's built-in server

```bash
cd src
php -S localhost:8000 -t public bin/dev-router.php
```

If PHP isn't installed on your machine, run it in Docker:

```bash
docker run --rm -p 8000:8000 -v "$PWD/src:/app" -w /app php:8.4-cli \
  php -S 0.0.0.0:8000 -t public bin/dev-router.php
```

Then open <http://localhost:8000>, <http://localhost:8000/demo> (interactive demo) or <http://localhost:8000/tasks> (example app; run `php bin/console demo:seed` with `APP_DEBUG=true` first to get `demo@example.com` / `password123`). `bin/dev-router.php` serves the pre-rendered pages from `public/` (`/about` → `about.html`) the same way nginx does, and sends everything else to `public/index.php`.

> **Important:** the web root must be `src/public/`, never `src/`. Serving `src/` would expose `.env`, `vendor/`, the SQLite database and the source code.

## Project layout

```
src/
├── App/                    # Application + framework core (namespace Albert\App)
│   ├── Core/               # Framework core (namespace Albert\App\Core)
│   │   ├── Container.php, EventListener.php, Kernel.php
│   │   ├── Http/           # Router, Route, Request, Response, middleware
│   │   ├── Database/       # Connection, Model, QueryBuilder, Relations/, Migrations/
│   │   ├── GraphQL/        # GraphQL server + endpoint controller
│   │   ├── Auth/           # AuthManager, Gate, tokens, Hasher, LoginThrottle, auth middleware
│   │   ├── Session/        # Server-side sessions, StartSession + VerifyCsrfToken middleware
│   │   ├── Security/       # Brute-force state store
│   │   ├── Support/        # Str, AppOverrides
│   │   ├── View/           # Twig wrapper, static site builder
│   │   └── Console/        # Built-in CLI commands + Scaffold/ (code generators)
│   ├── Commands/           # Console commands, registered automatically
│   ├── Http/Controllers/   # Controllers
│   ├── Models/             # Model subclasses (Post, User, Task)
│   ├── Policies/           # Authorization policies (TaskPolicy)
│   ├── migrations/         # Database migrations (bin/console migrate)
│   ├── graphql/schema.php  # GraphQL schema
│   ├── resources/views/    # Twig templates (pages/ = static pages, layouts/ = shared layouts)
│   └── routes/             # web.php (HTML routes), api.php (/api routes)
├── Custom/                 # Your overrides of App/ incl. App/Core (namespace Albert\Custom), see Custom/README.md
├── bin/console             # CLI entry point
├── bin/dev-router.php      # Router for PHP's built-in server
├── public/index.php        # HTTP front controller (web root)
├── public/assets/          # app.css + demo.js for the dynamic pages (the CSP forbids inline code)
├── bootstrap-low-level.php # Builds and wires the Kernel (shared by HTTP and CLI)
├── bootstrap.php           # Wiring + $kernel->run()
├── storage/                # SQLite database lives here by default
└── tests/                  # PHPUnit tests (Core, Http, Security)
```

## Usage

### Overriding App without editing it

To change something the app ships with, put the change in `src/Custom/` (namespace `Albert\Custom\`) at the same path, and leave `App/` alone. That way `App/` can be updated without merge conflicts. In `Custom/` you can:

- **Replace a class:** add a class that extends the App class it replaces, e.g. `Custom/Http/Controllers/TaskController.php`.
- **Replace a template:** `Custom/resources/views/tasks/index.twig`. It can build on the original with `{% extends '@app/tasks/index.twig' %}`.
- **Add or replace routes:** `Custom/routes/web.php` and `api.php` load first, so a route with the same method and URI replaces the App one.
- **Replace or add migrations:** a file with the same name replaces the App migration.
- **Replace the GraphQL schema:** `Custom/graphql/schema.php`.
- **Replace or add commands:** `Custom/Commands/`. A command with the same name replaces the App one.

See [`src/Custom/README.md`](src/Custom/README.md) for the details and limits. New features still go in `App/`, and that's where the `make:*` generators write.

### Routes

Register routes in `src/App/routes/web.php`:

```php
use Albert\App\Http\Controllers\HomeController;
use Albert\App\Core\Http\Router;

return function (Router $router): void {
    $router->get('/', [HomeController::class, 'index'], 'home');
    $router->get('/hello/{name}', [HomeController::class, 'hello'], 'hello');
};
```

Route parameters are available on `$request->attributes`. An action can be a `[Controller::class, 'method']` pair or a closure. If it returns an array or a `JsonSerializable` (e.g. a model), the kernel turns it into a `JsonResponse`; `null` becomes a `204`; anything else that isn't a `Response` is wrapped in a plain `Response`.

`$router->group('/prefix', fn (Router $r) => ..., $middleware)` prefixes URIs and adds middleware to every route inside it (groups nest). A path that exists for other methods returns `405` with an `Allow` header (`OPTIONS` gets `204` + `Allow`).

### REST API

API routes live in `src/App/routes/api.php`. The bootstrap loads them inside `$router->group('/api', ..., ApiMiddleware::class)`, so every route there is under `/api` and:

- request bodies must be JSON (`415` otherwise, `400` if malformed) and are parsed into `$request->request`;
- errors (404, 405, 422, 500, any `HttpException`) are JSON: `{"error": {"status": 422, "message": "...", "errors": {"title": ["..."]}}}`;
- responses default to `Cache-Control: no-store, private`.

```php
return function (Router $router): void {
    $router->resource('/posts', PostController::class);            // index, store, show, update (PUT+PATCH), destroy
    $router->resource('/tags', TagController::class, ['index', 'show']); // read-only subset
};
```

In a controller, validate input with `Validator::validate($request->request->all(), ['title' => 'required|string|max:200'])` (returns only the validated keys, throws a `422`), return `new JsonResponse($data)`, `JsonResponse::created($data, $location)` or `JsonResponse::noContent()`, and throw `HttpException::notFound()` / `new HttpException(403, '...')` for errors. `Model::paginate($perPage, $page)` returns a page of models plus totals, and `Model::findOrFail($id)` throws a 404. Rules: `required`, `sometimes`, `nullable`, `string`, `integer`, `numeric`, `boolean`, `array`, `email`, `date`, `min:n`, `max:n`, `in:a,b`.

A working example ships with the framework: `App/Models/Post.php` + `App/Http/Controllers/Api/PostController.php`. Create its table (`setup` already did, or run `migrate`), then try it:

```bash
php bin/console migrate
curl -X POST localhost:8080/api/posts -H 'Content-Type: application/json' -d '{"title":"Hello"}'
curl 'localhost:8080/api/posts?page=1&per_page=15'
curl -X PATCH localhost:8080/api/posts/1 -H 'Content-Type: application/json' -d '{"published":true}'
curl -X DELETE localhost:8080/api/posts/1
```

**CORS.** To call the API from a browser app on another origin, set `CORS_ALLOWED_ORIGINS` (e.g. `https://app.example.com,http://localhost:5173`). `CorsMiddleware` is registered globally but only acts on `/api` paths: it answers preflights itself (204, never reaching your routes), adds `Access-Control-Allow-Origin` / `Vary: Origin` to real responses (errors and 429s included), and leaves disallowed origins without CORS headers so the browser blocks them. Origins can be exact, a subdomain pattern (`https://*.example.com`), or `*`; `*` together with `CORS_ALLOW_CREDENTIALS=true` is refused at boot. See the table under [Configuration](#configuration).

Generate a complete resource (model, migration, REST controller, HTML controller, Twig views, and route registrations) with `make:crud`, see [Console](#console). For a bare REST controller use `php bin/console make:controller TagController --api`.

### GraphQL

`POST /api/graphql` runs GraphQL operations against the schema in `src/App/graphql/schema.php` (code-first, [webonyx/graphql-php](https://webonyx.github.io/graphql-php/)). The example schema has `posts`, `post(id)`, `createPost`, `updatePost` and `deletePost`:

```bash
curl -X POST localhost:8080/api/graphql -H 'Content-Type: application/json' \
     -d '{"query":"mutation { createPost(title: \"Hi\") { id title } }"}'
curl -X POST localhost:8080/api/graphql -H 'Content-Type: application/json' \
     -d '{"query":"{ posts(perPage: 5) { id title published } }"}'
```

Because the endpoint sits under `/api`, it gets JSON body enforcement, CORS and `no-store` like the REST routes. Defaults are production-safe: query depth (`GRAPHQL_MAX_DEPTH`, 10) and complexity (`GRAPHQL_MAX_COMPLEXITY`, 500) limits, introspection only when `APP_DEBUG=true`, no batching or GET, and internal error messages masked. Resolvers can throw `HttpException`/`ValidationException` or call `findOrFail()`: those messages reach the client, with the status and field errors under `extensions`.

### Controllers

Controllers are resolved through the container, so constructor dependencies are injected for you:

```php
namespace Albert\App\Http\Controllers;

use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\View\View;

readonly class HomeController
{
    public function __construct(private View $view) {}

    public function index(Request $request): Response
    {
        return new Response($this->view->render('welcome.twig', ['name' => 'World']));
    }
}
```

To scaffold a new controller, run `php bin/console make:controller PostController`.

### Middleware

Middleware implements `Albert\App\Core\Http\MiddlewareInterface`:

```php
public function handle(Request $request, Closure $next): Response
{
    $response = $next($request);
    $response->headers->set('X-Example', 'yes');
    return $response;
}
```

Register middleware globally with `$kernel->pushMiddleware(...)`, or attach it to a single route:

```php
$router->post('/login', [AuthController::class, 'login'])
    ->middleware(BruteForceMiddleware::forScope($store, 'login'));
```

### Sessions, authentication and authorization

Routes that need a login live in the "web" group of `App/routes/web.php`, which runs `StartSession` (server-side session in the `sessions` table) and `VerifyCsrfToken` (every POST needs the session's token):

```php
$router->group('/', function (Router $router) {
    $router->get('/login', [LoginController::class, 'show']);
    $router->post('/login', [LoginController::class, 'login']);

    $router->group('/', function (Router $router) {
        $router->get('/tasks', [TaskController::class, 'index']);
    }, Authenticate::class);                       // guests → /login (401 for JSON clients)
}, [StartSession::class, VerifyCsrfToken::class]);
```

In controllers, inject `AuthManager` (`attempt()`, `login()`, `logout()`, `user()`, `id()`) and `Gate`; read and write the session with `$request->session()` (`get/put/forget/flash/getFlash`). A `ValidationException` thrown on a form POST redirects back with the errors and the old input flashed. In Twig:

```twig
<form method="post" action="/tasks">
    {{ csrf_field() }}
    <input name="title" value="{{ old('title') }}">
    {% if errors('title') %}<p>{{ errors('title')|first }}</p>{% endif %}
</form>
{% if auth_check() %}Hello {{ auth_user().name }}{% endif %}
{% if can('update', task) %}<a href="/tasks/{{ task.id }}/edit">Edit</a>{% endif %}
```

Authorization uses abilities and policies, registered in `bootstrap-low-level.php`:

```php
$gate->define('admin', fn (User $user) => $user->is_admin);
$gate->policy(Task::class, TaskPolicy::class);   // TaskPolicy::update(User $user, Task $task): bool

$gate->authorize('update', $task);               // 403 (401 for guests) unless allowed
->middleware(Authorize::class . ':admin');      // route-level check
```

The JSON API is stateless: it never reads the session cookie, so it has no CSRF surface. API clients use bearer tokens instead. Users create them at `/account/tokens`, or with `POST /api/auth/token` or `bin/console token:create`. A token is shown once, and only its SHA-256 hash is stored. Each token carries abilities:

```php
$router->group('/', function (Router $router) {
    $router->get('/tasks', [TaskController::class, 'index'])->middleware(TokenAbility::class . ':tasks:read');
}, AuthenticateWithToken::class);              // 401 + WWW-Authenticate without a valid token
```

Middleware takes arguments as `Class:arg1,arg2`. What's built in: session cookies are HttpOnly, SameSite=Lax and `__Host-`/Secure on HTTPS. The session id is rotated on login and logout, and an unknown id is never adopted. Session rows are keyed by a hash of the id. CSRF tokens are compared in constant time, and cross-site `Origin`/`Sec-Fetch-Site` requests get a 403. Passwords are hashed with bcrypt (Argon2id optional) and rehashed when the cost changes; passwords longer than 72 bytes are rejected instead of truncated. Login takes the same time whether or not the email exists, failed logins are throttled per account+IP and per IP, and redirect targets are restricted to local paths.

### Models

```php
namespace Albert\App\Models;

use Albert\App\Core\Database\Model;

class User extends Model
{
    protected static string $table = 'users';              // default: snake_case plural of the class
    protected static array $fillable = ['name', 'email'];
    protected static array $hidden = ['password'];
    protected static array $casts = ['is_admin' => 'bool', 'settings' => 'json', 'last_login' => 'datetime'];
    protected static bool $timestamps = true;              // maintains created_at / updated_at (UTC)

    public function posts(): HasMany { return $this->hasMany(Post::class); }              // posts.user_id
    public function profile(): HasOne { return $this->hasOne(Profile::class); }          // profiles.user_id
    public function roles(): BelongsToMany { return $this->belongsToMany(Role::class); } // pivot role_user
}

class Post extends Model
{
    public function user(): BelongsTo { return $this->belongsTo(User::class); }          // posts.user_id
}

$user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
$user = User::findOrFail(1);                                // 404 if missing
$admins = User::where('is_admin', true);                    // simple equality, returns a list

$recent = Post::query()
    ->where('published', true)
    ->where('views', '>=', 100)
    ->where(fn ($q) => $q->where('lang', 'en')->orWhere('lang', 'pt'))
    ->with('user.profile')                                  // eager-load: 1 query per relation, not per row
    ->latest()->limit(10)->get();

$user->posts;                                               // lazy-load, cached on $user
$user->posts()->where('published', true)->count();          // constrained relation query
$user->posts()->create(['title' => 'Hi']);                  // sets user_id
$user->roles()->sync([1, 3]);                               // also attach() / detach()
$user->update(['name' => 'Ada L.']);                        // writes only changed columns
```

You must declare `$fillable`: by default nothing is mass-assignable. Table and column names (and operators and sort directions) are whitelisted and quoted, and values are always bound. Columns and relations listed in `$hidden` are left out of `toArray()` and `json_encode()`. Relationship methods must be public and declare their relation return type: that's how property access tells them apart from other methods.

Builder methods: `where`, `orWhere`, `whereIn`, `whereNotIn`, `whereNull`, `whereNotNull`, `orderBy`, `latest`, `limit`, `offset`, `select`, `join`, `with`, then `get`, `first`, `find`, `findOrFail`, `count`, `exists`, `pluck`, `paginate`, or bulk `update([...])` / `delete()`.

### Migrations

Migrations live in `src/App/migrations/` as `YYYY_MM_DD_HHMMSS_name.php` files that return a `Migration`:

```php
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id', 'users');               // FK + index, ON DELETE CASCADE
            $table->string('title', 200);
            $table->text('body')->setNotnull(false);
            $table->boolean('published')->setDefault(false);
            $table->timestamps();
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('posts');
    }
};
```

`Blueprint` is a Doctrine DBAL `Table` with shorthands (`id`, `string`, `text`, `integer`, `bigInteger`, `boolean`, `float`, `decimal`, `date`, `dateTime`, `json`, `timestamps`, `foreignId`). `$schema->table('posts', fn (Blueprint $t) => ...)` alters a table by diffing, and works on SQLite too. Each `migrate` run is one batch, and `migrate:rollback` undoes the latest batch. On SQLite and Postgres each migration runs in a transaction. MySQL commits DDL implicitly, so a migration that fails part-way there has to be cleaned up by hand.

### Static pages

Pages that don't change per request can be published as plain HTML. You still write them in Twig, with layouts, includes and blocks, but nginx serves the generated file and PHP never runs:

```
App/resources/views/pages/about.twig       ->  public/about.html        (URL /about)
App/resources/views/pages/index.twig       ->  public/index.html        (URL /)
App/resources/views/pages/docs/index.twig  ->  public/docs/index.html   (URL /docs)
```

```twig
{# App/resources/views/pages/about.twig #}
{% extends 'layouts/base.twig' %}

{% block content %}<h1>About</h1>{% endblock %}
```

Build after editing a template:

```bash
php bin/console static:build
```

How the build works:
- Shared layouts and partials go anywhere under `views/` outside `pages/`. Files or folders in `pages/` whose name starts with `_` are not built.
- Each page gets a `page` variable with `url`, `template` and `output`, for example to mark the current link in the nav. Undefined variables fail the build, so a typo doesn't produce a blank page.
- Generated files end with a `Generated by bin/console static:build` comment. The build only overwrites or deletes files that carry it, and it never touches hand-written files in `public/` unless you pass `--force`. HTML for a deleted template is removed on the next build.
- If a page has the same URL as a GET route, the build warns you, because the HTML file wins and the route would never run.

nginx sends static pages with the same security headers as PHP responses, plus `Cache-Control: no-cache`, so a rebuild shows up on the next visit and unchanged pages come back as a cheap `304`.

### Console

```bash
cd src
php bin/console list
php bin/console route:list
php bin/console static:build                # render views/pages/*.twig to public/*.html
php bin/console setup                       # first run: .env, storage/, migrations

php bin/console make:crud Product --fields="name:string,price:decimal,in_stock:boolean,notes:text?"
php bin/console migrate                     # then: /products (HTML), /api/products (JSON)

php bin/console make:model Tag --fields="name:string" -m   # model (+ migration)
php bin/console make:migration add_slug_to_posts --table=posts
php bin/console migrate:status
php bin/console migrate:rollback [--step=2]
php bin/console make:controller PostController [--api]
php bin/console make:middleware RequireApiKey
php bin/console make:console SendReport    # creates App/Commands/SendReport.php

php bin/console user:create alice@example.com --name=Alice [--admin]   # prompts for the password
php bin/console token:create alice@example.com --name=ci -a tasks:read --days=30
php bin/console demo:seed                   # demo user + tasks + posts (APP_DEBUG=true only)
```

`make:crud` writes the model (with `$fillable`, casts and timestamps), a create-table migration, a REST controller with validation rules (in `Http/Controllers/Api/`), an HTML controller with `index`/`show` Twig views, and adds the routes to `App/routes/web.php` and `api.php`. Use `--no-routes` to print the routes instead of editing those files. Field types: `string`, `text`, `integer`, `bigint`, `boolean`, `float`, `decimal`, `date`, `datetime`, `json`, and a `?` suffix makes a field nullable. Existing files are skipped unless you pass `--force`, and migrations are never overwritten. The generated HTML pages are read-only, and writes go through the JSON API. To add forms, follow the example task app: put the routes in the "web" group and add `{{ csrf_field() }}` to each form.

## Configuration

Settings come from environment variables, which can be loaded from `src/.env` (see [`src/.env.example`](src/.env.example)):

| Variable | Default | Purpose |
|---|---|---|
| `APP_DEBUG` | `false` | Shows exception messages on 500 pages and in GraphQL errors, and enables GraphQL introspection. Never enable in production. |
| `DB_CONNECTION` | `sqlite` | Database connection type. |
| `DB_DATABASE` | `storage/database.sqlite` | SQLite path or database name. |
| `DB_DRIVER`, `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` | – | Used for non-SQLite connections. |
| `GRAPHQL_MAX_DEPTH` | `10` | Deepest field nesting a GraphQL query may use. |
| `GRAPHQL_MAX_COMPLEXITY` | `500` | Maximum GraphQL query complexity (1 per field by default). |
| `TRUSTED_PROXIES` | – | Comma-separated IPs/CIDRs allowed to set `X-Forwarded-*`. |
| `CORS_ALLOWED_ORIGINS` | – (CORS off) | Comma-separated origins allowed to call `/api` from a browser: exact, `https://*.example.com`, or `*`. |
| `CORS_ALLOWED_METHODS` | `GET,POST,PUT,PATCH,DELETE` | Methods a preflight may request. |
| `CORS_ALLOWED_HEADERS` | `Content-Type,Authorization,X-Requested-With` | Request headers a preflight may request (`*` = any). |
| `CORS_EXPOSED_HEADERS` | `Location` | Response headers the calling page may read. |
| `CORS_MAX_AGE` | `600` | Seconds browsers may cache a preflight. |
| `CORS_ALLOW_CREDENTIALS` | `false` | Allow cookies/HTTP auth cross-origin (not with `*`). |
| `CORS_PATHS` | `/api,/api/*` | Paths CORS applies to; a trailing `*` is a prefix match. |
| `BRUTALFORCE_ENABLED` | `true` | Turns the site-wide flood guard on or off. |
| `BRUTALFORCE_THRESHOLD` | `0.5` | Average seconds between requests that counts as "too fast". |
| `BRUTALFORCE_VIOLATIONS` | `30` | Fast requests in a row before a lockout. |
| `BRUTALFORCE_LOCK_STEPS` | `60,300,900` | Progressive lockout durations in seconds. |
| `SESSION_LIFETIME` | `120` | Minutes of inactivity before a session expires. |
| `SESSION_SECURE_COOKIE` | `auto` | `auto` sets Secure on HTTPS requests; `true`/`false` forces it. |
| `SESSION_SAME_SITE` | `lax` | `lax` or `strict` (`none` is refused). |
| `SESSION_COOKIE` | `albert_session` | Cookie name (gets a `__Host-` prefix on HTTPS). |
| `BCRYPT_ROUNDS` | `12` | bcrypt cost (minimum 10). |
| `PASSWORD_HASH_ALGO` | `bcrypt` | `argon2id` if PHP was built with it. |
| `LOGIN_MAX_ATTEMPTS` | `5` | Failed logins per email+IP within `LOGIN_DECAY_SECONDS`. |
| `LOGIN_MAX_ATTEMPTS_PER_IP` | `50` | Failed logins per IP, for any email. |
| `LOGIN_DECAY_SECONDS` | `900` | Window for the login counters. |

## Development

All commands run from `src/`:

```bash
composer test            # main PHPUnit suite
composer test:security   # security test suite
composer pentest         # black-box probe against http://localhost:8080 (pass a base URL to override)
composer analyse         # PHPStan (level 5)
composer cs-check        # PHPCS (PSR-12)
composer cs-fix          # auto-fix coding style
```

To run a single test file:

```bash
vendor/bin/phpunit tests/Http/RouterTest.php
```

## Roadmap and design docs

- [`src/todo.md`](src/todo.md): the 12-phase roadmap.
- [`docs/index.html`](docs/index.html): the framework guide.

## License

MIT. See `composer.json`.
