# Albert Framework

A small, modern PHP 8.3+ web framework (Composer package `albert/framework`, working title "Nexus" in the design docs). It provides a DI container, an event dispatcher, a router with a middleware pipeline, a minimal Active Record layer on Doctrine DBAL, Twig views, a Symfony Console CLI and a built-in security layer.

> **Status: early MVP.** There is no authentication, no full ORM (relationships and migrations) and no packaging yet. See [`src/todo.md`](src/todo.md) for what is done and what is still open.

## Features

- **DI container** (PSR-11): `bind()`, `singleton()`, `instance()` and reflection-based constructor autowiring.
- **Router**: `get/post/put/patch/delete` routes with `{param}` segments, named routes and per-route middleware.
- **Middleware pipeline**: onion-style, with global and route-level middleware (instances or container-resolvable class names).
- **Database**: Doctrine DBAL connection. It uses SQLite with no configuration and switches to MySQL or Postgres through env vars. A minimal `Model` base class provides `all`, `find`, `where`, `create`, `save` and `delete`.
- **Views**: Twig templates.
- **CLI**: `route:list`, `make:controller`, `make:console`. Any command you put in `App/Commands/` is registered automatically.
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
cp .env.example .env    # optional: the defaults work out of the box
```

### Run with Docker Compose

From the repository root:

```bash
docker-compose up --build
```

The app is served at <http://localhost:8080>. nginx only mounts `src/public/`, and PHP-FPM gets the rest of `src/`.

### Run with PHP's built-in server

```bash
cd src
php -S localhost:8000 -t public public/index.php
```

If PHP isn't installed on your machine, run it in Docker:

```bash
docker run --rm -p 8000:8000 -v "$PWD/src:/app" -w /app php:8.4-cli \
  php -S 0.0.0.0:8000 -t public public/index.php
```

Then open <http://localhost:8000> or <http://localhost:8000/hello/you>.

> **Important:** the web root must be `src/public/`, never `src/`. Serving `src/` would expose `.env`, `vendor/`, the SQLite database and the source code.

## Project layout

```
src/
├── App/                    # Your application code (namespace Albert\App)
│   ├── Commands/           # Console commands, registered automatically
│   ├── Http/Controllers/   # Controllers
│   ├── Models/             # Model subclasses
│   ├── resources/views/    # Twig templates
│   └── routes/web.php      # Route table
├── Core/                   # Framework core (namespace Albert\Core)
│   ├── Container.php, EventListener.php, Kernel.php
│   ├── Http/               # Router, Route, Request, Response, middleware
│   ├── Database/           # Connection, Model
│   ├── Security/           # Brute-force state store
│   ├── View/               # Twig wrapper
│   └── Console/Commands/   # Built-in CLI commands
├── bin/console             # CLI entry point
├── public/index.php        # HTTP front controller (web root)
├── bootstrap-low-level.php # Builds and wires the Kernel (shared by HTTP and CLI)
├── bootstrap.php           # Wiring + $kernel->run()
├── storage/                # SQLite database lives here by default
└── tests/                  # PHPUnit tests (Core, Http, Security)
```

## Usage

### Routes

Register routes in `src/App/routes/web.php`:

```php
use Albert\App\Http\Controllers\HomeController;
use Albert\Core\Http\Router;

return function (Router $router): void {
    $router->get('/', [HomeController::class, 'index'], 'home');
    $router->get('/hello/{name}', [HomeController::class, 'hello'], 'hello');
};
```

Route parameters are available on `$request->attributes`. An action can be a `[Controller::class, 'method']` pair or a closure. If it returns something other than a `Response`, the kernel wraps it in a plain `Response`.

### Controllers

Controllers are resolved through the container, so constructor dependencies are injected for you:

```php
namespace Albert\App\Http\Controllers;

use Albert\Core\Http\Request;
use Albert\Core\Http\Response;
use Albert\Core\View\View;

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

Middleware implements `Albert\Core\Http\MiddlewareInterface`:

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

### Models

```php
namespace Albert\App\Models;

use Albert\Core\Database\Model;

class User extends Model
{
    protected static string $table = 'users';
    protected array $fillable = ['name', 'email'];
    protected array $hidden = ['password'];
}

$user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
$found = User::find(1);
$admins = User::where('role', 'admin');
```

You must declare `$fillable`: by default nothing is mass-assignable. Table and column names are whitelisted and quoted. Columns listed in `$hidden` are left out of `toArray()` and `json_encode()`.

### Console

```bash
cd src
php bin/console list
php bin/console route:list
php bin/console make:controller PostController
php bin/console make:console SendReport    # creates App/Commands/SendReport.php
```

## Configuration

Settings come from environment variables, which can be loaded from `src/.env` (see [`src/.env.example`](src/.env.example)):

| Variable | Default | Purpose |
|---|---|---|
| `APP_DEBUG` | `false` | Shows exception messages on 500 pages. Never enable in production. |
| `DB_CONNECTION` | `sqlite` | Database connection type. |
| `DB_DATABASE` | `storage/database.sqlite` | SQLite path or database name. |
| `DB_DRIVER`, `DB_HOST`, `DB_PORT`, `DB_USERNAME`, `DB_PASSWORD` | – | Used for non-SQLite connections. |
| `TRUSTED_PROXIES` | – | Comma-separated IPs/CIDRs allowed to set `X-Forwarded-*`. |
| `BRUTALFORCE_ENABLED` | `true` | Turns the site-wide flood guard on or off. |
| `BRUTALFORCE_THRESHOLD` | `0.5` | Average seconds between requests that counts as "too fast". |
| `BRUTALFORCE_VIOLATIONS` | `30` | Fast requests in a row before a lockout. |
| `BRUTALFORCE_LOCK_STEPS` | `60,300,900` | Progressive lockout durations in seconds. |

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
