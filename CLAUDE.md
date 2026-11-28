# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project state

This is an early-stage PHP framework (Composer package `albert/framework`, working title "Nexus"). A functional core MVP exists: DI container, event dispatcher, router with a middleware pipeline, a minimal database layer, Twig-based views, a small CLI and a security layer (security headers + brute-force guard). There is no auth, no full ORM (relationships/migrations), no example apps beyond the demo routes, and no packaging/deployment tooling yet — see `src/todo.md` for exactly what's done vs. still open. User-facing docs are `README.md` (repo root) and `docs/index.html` (framework guide).

Everything lives under `src/`, which holds two namespaces, both under the single PSR-4 prefix `Albert\` → `src/`:

- `src/Core/` (`Albert\Core\…`) — the framework core.
- `src/App/` (`Albert\App\…`) — application code (controllers, models, commands, routes, views), kept separate so core updates don't touch user code.

### Core (`src/Core/`)

- `Container.php` — PSR-11 (`ContainerInterface`) DI container: `bind()`/`singleton()`/`instance()`, plus reflection-based constructor autowiring via `resolve()`/`get()`. Unresolvable dependencies throw `RuntimeException`.
- `EventListener.php` — in-memory pub/sub: `listen(string $event, callable $listener)`, `dispatch(string $event, mixed ...$payload): array` (collects each listener's return value), `forget()`, `hasListeners()`.
- `Kernel.php` — owns a `Container`, `EventListener`, and `Http\Router` (all self-registered into the container). `handle(Request): Response` matches the request against the router, binds route params onto `$request->attributes`, runs the middleware pipeline (global + per-route), dispatches to the controller/closure, and converts non-`Response` return values to a plain `Response`. Wraps the whole thing in a try/catch that emits a 500 (message shown only when `APP_DEBUG=true`). Dispatches `kernel.handling` / `kernel.handled` / `kernel.exception` events around this. `run()` builds the request from PHP globals and sends the response.

### HTTP (`src/Core/Http/`)

- `Request.php` / `Response.php` — thin subclasses of Symfony HttpFoundation's `Request`/`Response`.
- `Router.php` / `Route.php` — register routes with `get()/post()/put()/patch()/delete(uri, action, ?name)` (each returns the `Route`); `{param}` URI segments become named capture groups exposed on `$request->attributes`. `Router::match()` returns the first `Route` whose method+path match, or `null` (→ 404 in the Kernel). `Router::match()` uses `getRealMethod()` (no `X-HTTP-Method-Override`), regex-quotes literal route segments, and `rawurldecode`s parameters.
- `MiddlewareInterface.php` — `handle(Request $request, Closure $next): Response`. The Kernel builds an onion-style pipeline from global middleware (`Kernel::pushMiddleware()`) plus any route-specific middleware (`Route::middleware()`); middleware can be passed as an instance or a container-resolvable class string. Global middleware wraps routing, so it also runs for 404s; route middleware runs after matching.
- `Middleware/AddHeaderMiddleware.php` — minimal reference implementation (not registered: it adds a fingerprinting `X-Powered-By` header).
- `Middleware/SecurityHeadersMiddleware.php` — registered globally (outermost): CSP, `X-Frame-Options`, `nosniff`, `Referrer-Policy`, HSTS on HTTPS; strips `X-Powered-By`.
- `Middleware/BruteForceMiddleware.php` — request-cadence guard built on `rmanara/brutalforce` (pinned to `2.0.x-dev@dev`: the 2.0.1 Packagist release predates the store/lockout API). Registered globally with a loose policy (tunable via `BRUTALFORCE_*` env vars, disable with `BRUTALFORCE_ENABLED=false`); use `BruteForceMiddleware::forScope($store, 'login')` for strict per-route limits. Returns 429 + `Retry-After`, fails open if the store errors.

### Security (`src/Core/Security/BruteForce/`)

- `DatabaseStateStore.php` — server-side brute-force state (DBAL table `brutalforce_state`). Never use the library's `SessionStore`, which a bot bypasses by dropping cookies.
- `FixedClientResolver.php` — resolves the client key passed in (the middleware uses `Request::getClientIp()`, which honours `TRUSTED_PROXIES` only), instead of the library's left-most-XFF `TrustedProxyResolver`.

### Database (`src/Core/Database/`)

- `Connection.php` — `Connection::fromEnv($basePath)` builds a `Doctrine\DBAL\Connection` from env vars. Defaults to zero-config SQLite at `storage/database.sqlite` (relative to `src/`) when `DB_CONNECTION` is unset; set `DB_CONNECTION`/`DB_DRIVER`/`DB_HOST`/`DB_PORT`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD` for MySQL/Postgres/etc. **Important:** never default DB storage into a path that differs from an existing source directory only by case (e.g. `database/` vs. `Database/`) — this repo is developed on a case-insensitive filesystem (macOS default) where the two would silently collide; that's why the storage default lives under `storage/`.
- `Model.php` — minimal Active Record: `all()`, `find($id)`, `where($column, $value)`, `create($attributes)`, `save()`, `delete()`. Subclasses set `protected static string $table` and **must declare `$fillable`** (default `$guarded = ['*']` makes nothing mass-assignable; `create()` throws if no given key is fillable). `$hidden` columns are left out of `toArray()`/`json_encode()`. Table/column identifiers are whitelisted (`^[A-Za-z_][A-Za-z0-9_]*$`) and quoted — never concatenate identifiers into SQL yourself. No relationships, casting, or migrations — `Model::setConnection()` is called once at bootstrap.

### View (`src/Core/View/`)

- `View.php` — thin wrapper around a Twig `Environment` with a `FilesystemLoader`. `render(string $template, array $data = []): string`. Templates live in `src/App/resources/views/`.

### Console (`src/Core/Console/Commands/`)

- `MakeControllerCommand.php` (`make:controller {name}`) — scaffolds a controller (namespace `Albert\App\Http\Controllers`) into `src/App/Http/Controllers/`.
- `MakeConsoleCommand.php` (`make:console {name}`) — scaffolds a Symfony Console command (namespace `Albert\App\Commands`) into `src/App/Commands/`.
- `RouteListCommand.php` (`route:list`) — prints all registered routes as a table.
- Entry point is `src/bin/console` (Symfony Console `Application`). It registers the three built-ins, then globs `src/App/Commands/*.php` and auto-registers every instantiable `Albert\App\Commands\<File>` class. **Do not name a CLI entry point `console` directly under `src/`** — it collides case-insensitively with the `Console/` directory on this filesystem (`bin/console` sidesteps it).

### Application code (`src/App/`)

- `App/Http/Controllers/` — e.g. `HomeController.php` (demo controller; `readonly`, gets `View` injected), plus anything `make:controller` scaffolds.
- `App/Models/` — user `Albert\Core\Database\Model` subclasses (empty aside from `.gitkeep`).
- `App/Commands/` — app console commands (e.g. `TestCommand.php`, `app:test`), auto-registered by `bin/console`.
- `App/routes/web.php` — the route table: a closure that receives the `Router` and registers routes (`/` and `/hello/{name}` today).
- `App/resources/views/` — Twig templates (e.g. `welcome.twig`).

### Wiring it together

- `src/bootstrap-low-level.php` — builds a fully-wired `$kernel` without handling a request (shared by HTTP and `bin/console`): loads `.env` (if present) via `vlucas/phpdotenv` with `createUnsafeImmutable` so `getenv()` sees it; registers `View` (pointed at `App/resources/views`, Twig debug = `APP_DEBUG`) and the DBAL `Connection` into the container; calls `Model::setConnection()`; applies `TRUSTED_PROXIES`; registers `SecurityHeadersMiddleware` then `BruteForceMiddleware` globally (plus `DatabaseStateStore` in the container); loads `App/routes/web.php` against `$kernel->router()`.
- `src/bootstrap.php` = that + `$kernel->run()`. The HTTP entry point is `src/public/index.php` — **the web root is `src/public/`, never `src/`** (otherwise `.env`, `vendor/`, the SQLite DB and source are downloadable).
- `src/.env.example` — copy to `src/.env` to override defaults (`APP_DEBUG`, `DB_*`, `TRUSTED_PROXIES`, `BRUTALFORCE_*`).

### Roadmap docs

- `src/todo.md` — 12-phase roadmap; phases 1–7 done at MVP scope (with a few phase-7 items open: broader scaffolding, REST/GraphQL, model/CRUD generator), phases 8–12 (auth, example apps, formal docs, packaging/deployment, presentation) not started — check this file before assuming a feature is missing or present.
- The architecture spec and Laravel research notes referenced by earlier versions of this file are not in the repo.

## Autoloading

`src/composer.json` maps a single PSR-4 prefix `Albert\` → `./` (i.e. `src/`), so `Albert\Core\Kernel` resolves to `src/Core/Kernel.php` and `Albert\App\Http\Controllers\HomeController` to `src/App/Http/Controllers/HomeController.php`. Tests use `Albert\Tests\` → `tests/`. A new class just needs a matching directory under `src/` with matching case — no `dump-autoload` needed. If you change `autoload.psr-4`, regenerate via Docker (no local `composer`/`php` in this environment): `docker run --rm -v "$PWD/src:/app" -w /app composer:2 dump-autoload`.

## Commands

All Composer commands run from `src/` (that's where `composer.json` lives, not the repo root).

```bash
cd src
composer install         # install dependencies (vendor/ is already populated in this checkout)
composer test            # phpunit, main suite (config: phpunit.xml; tests in tests/Core, tests/Http)
composer test:security   # pen-test suite (tests/Security): every test asserts secure behaviour
composer pentest         # black-box probe: bash tests/Security/pentest.sh [base_url], default http://localhost:8080
composer analyse         # phpstan analyse (config: phpstan.neon, level 5)
composer cs-check        # phpcs (config: phpcs.xml, PSR-12)
composer cs-fix          # phpcbf
```

Run a single test: `vendor/bin/phpunit tests/Http/RouterTest.php`. No `php` binary is available on the host in this environment — run these via Docker, e.g. `docker run --rm -v "$PWD/src:/app" -w /app php:8.4-cli php vendor/bin/phpunit`.

## Running the app

`docker-compose.yml` (repo root) defines two services:

- `php_backend` — built from `docker/Dockerfile-php` (`php:8.5-fpm`, with `pdo_mysql`, `gd`, `zip`, and Composer), mounting `./src` at `/var/www/html`.
- `nginx` — mounts **only** `./src/public` (read-only) at `/var/www/html/public` plus `docker/nginx.conf` and `docker/errorFolder` (custom error pages); proxies PHP to `php_backend:9000` with `SCRIPT_FILENAME` pinned to `index.php`; serves on host port **8080**.

```bash
docker-compose up --build
```

`composer.json` requires `php: ^8.3`; the FPM image is 8.5. Confirm `pdo_sqlite` is present if you change the base image (the default SQLite DB needs it).

For quick manual testing without Compose:

```bash
docker run --rm -p 8000:8000 -v "$PWD/src:/app" -w /app php:8.4-cli php -S 0.0.0.0:8000 -t public public/index.php
```
