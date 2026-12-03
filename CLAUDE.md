# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project state

This is an early-stage PHP framework (Composer package `albert/framework`, working title "Nexus"). A functional core MVP exists: DI container, event dispatcher, router with a middleware pipeline, an Active Record ORM (query builder, relationships, eager loading, casts, migrations), REST + GraphQL APIs, Twig-based views, a CLI with code generators, sessions + authentication + authorization (session login, CSRF, bearer tokens, Gate/policies), a security layer (security headers + brute-force guard + login throttle), an example task app (`/tasks`, `/api/tasks`) and an interactive demo page (`/demo`). There is no packaging/deployment tooling yet — see `src/todo.md` for exactly what's done vs. still open. User-facing docs are `README.md` (repo root) and `docs/index.html` (framework guide).

Everything lives under `src/`, which holds two namespaces, both under the single PSR-4 prefix `Albert\` → `src/`:

- `src/Core/` (`Albert\Core\…`) — the framework core.
- `src/App/` (`Albert\App\…`) — application code (controllers, models, commands, routes, views), kept separate so core updates don't touch user code.

### Core (`src/Core/`)

- `Container.php` — PSR-11 (`ContainerInterface`) DI container: `bind()`/`singleton()`/`instance()`, plus reflection-based constructor autowiring via `resolve()`/`get()`. Unresolvable dependencies throw `RuntimeException`.
- `EventListener.php` — in-memory pub/sub: `listen(string $event, callable $listener)`, `dispatch(string $event, mixed ...$payload): array` (collects each listener's return value), `forget()`, `hasListeners()`.
- `Kernel.php` — owns a `Container`, `EventListener`, and `Http\Router` (all self-registered into the container). `handle(Request): Response` matches the request against the router, binds route params onto `$request->attributes`, runs the middleware pipeline (global + per-route), dispatches to the controller/closure, and converts non-`Response` return values (array/`JsonSerializable` → `JsonResponse`, `null` → 204, else a plain `Response`). Exceptions become a 500 (message shown only when `APP_DEBUG=true`), a 400 for HttpFoundation `RequestExceptionInterface` (e.g. `InputBag::get()` on array input), or the `HttpException`'s own status/message, as JSON when `wantsJson()`. Dispatches `kernel.handling` / `kernel.handled` / `kernel.exception` events around this. `run()` builds the request from PHP globals and sends the response.

### HTTP (`src/Core/Http/`)

- `Request.php` / `Response.php` — subclasses of Symfony HttpFoundation's `Request`/`Response`. `Request` adds `isJson()`, `wantsJson()` (request format `json`, JSON body, or JSON preferred in `Accept`) and `json()` (decodes the body; 400 `HttpException` if malformed/scalar), and `session()` (the app session set by `StartSession` — not Symfony's native `getSession()`).
- `JsonResponse.php` — JSON `Response` (`created()`, `noContent()`, `error()`). The Kernel converts array/`JsonSerializable` action results to it and `null` to 204.
- `Exception/HttpException.php` / `Exception/ValidationException.php` — thrown to end a request with a status; the message is client-facing (shown even without `APP_DEBUG`). The Kernel renders exceptions inside the global middleware (so error responses get security headers), as JSON when `wantsJson()`.
- `Validator.php` — `Validator::validate($data, $rules)`: returns only keys with rules, throws `ValidationException` (422). Rules: `required sometimes nullable string integer numeric boolean array email date min:n max:n in:a,b confirmed` (`confirmed` = `<field>_confirmation` identical).
- `Middleware/ApiMiddleware.php` — applied to the `/api` group: sets request format `json`, requires JSON bodies (415), parses them into `$request->request`, defaults `Cache-Control: no-store, private`.
- `Router.php` / `Route.php` — register routes with `get()/post()/put()/patch()/delete(uri, action, ?name)` (each returns the `Route`); `{param}` URI segments become named capture groups exposed on `$request->attributes`. `group(prefix, callback, middleware)` prefixes URIs + adds middleware (nests; group middleware runs before route middleware). `resource(uri, Controller, ?only)` registers index/store/show/update(PUT+PATCH)/destroy, named by dotted full URI (`api.posts.show`). `Router::match()` returns the first `Route` whose method+path match, or `null` → the Kernel returns 405 + `Allow` if `allowedMethods()` is non-empty (`OPTIONS` → 204 + `Allow`), else 404. `Router::match()` uses `getRealMethod()` (no `X-HTTP-Method-Override`), regex-quotes literal route segments, and `rawurldecode`s parameters.
- `MiddlewareInterface.php` — `handle(Request $request, Closure $next): Response`. The Kernel builds an onion-style pipeline from global middleware (`Kernel::pushMiddleware()`) plus any route-specific middleware (`Route::middleware()`); middleware can be passed as an instance or a container-resolvable class string. A string `Class:arg1,arg2` passes the args as extra string parameters after `$next` (split on the first `:` then `,` — so `TokenAbility::class . ':tasks:read'` gets `'tasks:read'`). Global middleware wraps routing, so it also runs for 404s; route middleware runs after matching.
- `RedirectResponse.php` — use this, not Symfony's (pipeline is typed to `Albert\Core\Http\Response`). `safePath()` (local paths only: rejects `//`, `/\`, schemes, control chars) and `back()` (same-host Referer only) — route every user-influenced redirect target through them.
- `Middleware/AddHeaderMiddleware.php` — minimal reference implementation (not registered: it adds a fingerprinting `X-Powered-By` header).
- `Middleware/SecurityHeadersMiddleware.php` — registered globally (outermost): CSP, `X-Frame-Options`, `nosniff`, `Referrer-Policy`, HSTS on HTTPS; strips `X-Powered-By`.
- `Middleware/CorsMiddleware.php` — registered globally (after security headers, before brute force, so 429s carry CORS headers) via `CorsMiddleware::fromEnv()`; off unless `CORS_ALLOWED_ORIGINS` is set. Only acts on `CORS_PATHS` (default `/api`, `/api/*`). Answers preflights itself (204; never reaches routing), adds `Allow-Origin` (echoed origin, or `*` for wildcard) + `Vary: Origin` to real responses; disallowed origins/methods/headers get no CORS headers. Origins: exact, `https://*.example.com` (needs ≥1 subdomain label), or `*`; constructor rejects malformed origins and `*` + credentials. Echoed `Access-Control-Request-Headers` are filtered to RFC 9110 tokens. Must build `Albert\Core\Http\Response` (the Kernel pipeline is typed to it), not Symfony's.
- `Middleware/BruteForceMiddleware.php` — request-cadence guard built on `rmanara/brutalforce` (pinned to `2.0.x-dev@dev`: the 2.0.1 Packagist release predates the store/lockout API). Registered globally with a loose policy (tunable via `BRUTALFORCE_*` env vars, disable with `BRUTALFORCE_ENABLED=false`); use `BruteForceMiddleware::forScope($store, 'login')` for strict per-route limits. Returns 429 + `Retry-After`, fails open if the store errors.

### Sessions (`src/Core/Session/`)

- `Session` — per-request data (`get/put/forget/pull/all`), `flash()`/`getFlash()` (readable for exactly the next request; stored under `_flash`), `token()`/`regenerateToken()` (CSRF), `regenerate()` (new id, old one destroyed on save), `invalidate()`. Values must be JSON-serialisable (store ids, not models). Ids are 64 hex chars.
- `SessionManager` — `load($cookieValue)` (unknown/malformed/expired ids get a fresh id — never adopt a client-chosen id), `save()` (skips empty never-stored sessions, so anonymous visitors cost no write and get no cookie; rewrites untouched sessions at most every 60 s; probabilistic GC via `SessionConfig::$lottery`), `current()`/`require()` (the session of the request in flight; null on API routes).
- `SessionStore` interface: `DatabaseSessionStore` (table `sessions`, JSON payload, row id = SHA-256 of the session id) and `ArraySessionStore` (tests). `SessionConfig::fromEnv()` (`SESSION_*`): cookie is HttpOnly, SameSite lax/strict (`none` refused), no Expires, `__Host-` prefix + Secure on HTTPS.
- `Middleware/StartSession` — loads the session into `$request->session()` (`Request::SESSION_ATTRIBUTE`) and `SessionManager::current()`, saves it, sets/clears the cookie, adds `Cache-Control: private` when a session exists. Converts a `ValidationException` on a non-JSON request into a 303 back (same-host Referer, else `/`) with `errors` + `old` input flashed (password fields never flashed).
- `Middleware/VerifyCsrfToken` — non-GET/HEAD/OPTIONS (by `getRealMethod()`) need `_token` (form) or `X-CSRF-Token` matching the session token (`hash_equals`) → else 419; `Origin` ≠ own origin, `Origin: null`, or `Sec-Fetch-Site` other than same-origin/none → 403. Read the token with `request->all()[...]`, never `get()` (throws on arrays).

### Auth (`src/Core/Auth/`)

- `AuthServiceProvider::register($kernel, $connection, User::class, ...)` — wires `SessionManager`, `AuthManager`, `Gate`, `TokenRepository`, `LoginThrottle` into the container, the Twig extension into the given `View`, and a `kernel.handling` listener that resets per-request auth state (one Kernel serves many requests in tests/long-running workers). Returns the `Gate`. Tests use it via `tests/Support/AppTestCase.php` (in-memory SQLite, real routes, cookie jar).
- `AuthManager` — session guard (`attempt/validate/login/logout/user/check/id`; session key `auth.user_id`; `login()` regenerates the session id **and** CSRF token) and token guard (`actingAs($user, $token)`, `token()`, `tokenCan()`). User cache is keyed to the current `Session` object. `validate()` calls `Hasher::burn()` for unknown emails (equal timing) and rehashes on cost change. Emails are normalised (trim + lower-case).
- `Hasher` — `password_hash` bcrypt (`BCRYPT_ROUNDS`, min 10) or Argon2id (`PASSWORD_HASH_ALGO`); rejects >72-byte bcrypt input.
- `AccessToken` (Model, table `personal_access_tokens`, `token` = SHA-256, `$hidden`) + `TokenRepository` (`create()` returns `['token' => AccessToken, 'plainText' => 'alb_<64 hex>']` — the plain text is never stored anywhere, including the session; `find()` touches `last_used_at` at most every 60 s; `revoke()` is scoped to the owner).
- `Gate` — `define()`, `policy(Model::class, Policy::class)` (ability `view-any` → method `viewAny`; class-string subject → method gets only the user), `before()`, `allows/denies/authorize` (403, or 401 for guests). Deny by default; only `=== true` allows; guests only pass callbacks whose first param is nullable.
- `LoginThrottle` — failed logins per (email, IP) and per IP in the brute-force `StateStoreInterface` (`DatabaseStateStore`, flushed after each change). Callers: `lockedFor()` → refuse, `hit()` on failure, `clear()` on success.
- `Middleware/` — `Authenticate[:/login]` (guest → 302 to login, remembers GET target in `auth.intended`; 401 JSON for `wantsJson()`), `RedirectIfAuthenticated[:/home]`, `AuthenticateWithToken[:ability,...]` (only the `Authorization: Bearer` header; 401 + `WWW-Authenticate`; resets auth in `finally`), `TokenAbility:ability` (403 `insufficient_scope`; session users pass), `Authorize:ability` (Gate check).
- `AuthTwigExtension` — `csrf_token() csrf_field() auth_user() auth_check() can() flash() old() errors()`; all safe to call without a session (static pages). Calling `csrf_token()`/`csrf_field()` creates the session, so keep them out of layouts that guests see on stateless pages.

### Security (`src/Core/Security/BruteForce/`)

- `DatabaseStateStore.php` — server-side brute-force state (DBAL table `brutalforce_state`, one row per client+key). Never use the library's `SessionStore`, which a bot bypasses by dropping cookies. Writes are **buffered**: `set()`/`remove()` only touch memory; `flush()` writes them as one multi-row upsert (`ON CONFLICT` on SQLite/Postgres, `ON DUPLICATE KEY` on MySQL, update-then-insert elsewhere). `BruteForceMiddleware` calls `flush()` right after the decision (before the app runs); `__destruct` flushes leftovers. The table is created lazily on `TableNotFoundException`, not with `CREATE TABLE IF NOT EXISTS` per request. This took the guard from ~2.3 ms to ~30 µs per request — don't reintroduce per-`set()` writes.
- `FixedClientResolver.php` — resolves the client key passed in (the middleware uses `Request::getClientIp()`, which honours `TRUSTED_PROXIES` only), instead of the library's left-most-XFF `TrustedProxyResolver`.

### Database (`src/Core/Database/`)

- `Connection.php` — `Connection::fromEnv($basePath)` builds a `Doctrine\DBAL\Connection` from env vars. Defaults to zero-config SQLite at `storage/database.sqlite` (relative to `src/`) when `DB_CONNECTION` is unset; set `DB_CONNECTION`/`DB_DRIVER`/`DB_HOST`/`DB_PORT`/`DB_DATABASE`/`DB_USERNAME`/`DB_PASSWORD` for MySQL/Postgres/etc. SQLite connections get `SqlitePragmas` (DBAL driver middleware, runs on connect): `journal_mode=WAL`, `synchronous=NORMAL`, `busy_timeout=5000` — without it, concurrent FPM workers serialise on SQLite's write lock (PDO's default wait is 60 s). WAL creates `-wal`/`-shm` files next to the DB (gitignored). **Important:** never default DB storage into a path that differs from an existing source directory only by case (e.g. `database/` vs. `Database/`) — this repo is developed on a case-insensitive filesystem (macOS default) where the two would silently collide; that's why the storage default lives under `storage/`.
- `Model.php` — Active Record: static `all()`, `find()`, `findOrFail()` (throws `ModelNotFoundException`, an `HttpException` 404), `where($column, $value)` (equality, returns a list — kept for BC), `count()`, `paginate()`, `create()`, `query()`, `with()`; `__callStatic` forwards anything else to `query()`. Instance `save()` (INSERT when not `isPersisted()`, else UPDATE of `getDirty()` columns only), `update()`, `delete()`, `refresh()`, `load()`. `$table` defaults to the snake plural of the class. **Must declare `$fillable`** (default `$guarded = ['*']`). `$hidden` hides columns *and* relations from `toArray()`. `$casts` (`int float string bool json datetime`) convert on set (to DB form: bool→0/1, json→string, datetime→UTC `Y-m-d H:i:s`) and on get; `$attributes` always holds the raw DB form. `$timestamps = true` maintains `created_at`/`updated_at` (auto-cast as datetime). Relationship methods must be **public with a declared Relation return type** — `isRelationMethod()` uses reflection on that, which is what keeps `$model->delete` from calling `delete()`. All identifiers go through `Model::quoteIdentifier()` (whitelist `[schema.][table.]column`, then DBAL-quoted) — never concatenate identifiers into SQL yourself. The connection is one static shared by all models (`Model::setConnection()` at bootstrap).
- `QueryBuilder.php` — per-model fluent builder (`where` with whitelisted operators / closure groups / null → IS NULL, `orWhere`, `whereIn`/`NotIn`/`Null`/`NotNull`, `orderBy`, `latest`, `limit`/`offset`/`forPage`, `select`, `join`, `with('a.b')`; terminals `get first find findOrFail count exists pluck paginate update delete`). Bulk `update()`/`delete()` skip fillable/casts/timestamps.
- `Relations/` — `HasOne`, `HasMany` (`create()`/`save()` set the FK), `BelongsTo` (`associate()`), `BelongsToMany` (pivot default `<a>_<b>` sorted singular snake names; `attach/detach/sync`; selects the parent key as `pivot_parent_key__` and strips it). A relation keeps the *unscoped* definition query (so `->where()` in the definition applies to eager loads too) and adds the parent constraint in `scopedQuery()`; `__call` runs chainable calls on both and terminals on the scoped clone. Eager loading = one `whereIn` query per relation, matched back in PHP.
- `Migrations/` — `Migration` (abstract `up`/`down(Schema)`), `Schema` (`create`, `table` (alter via DBAL comparator; introspects twice so from/to don't share objects), `drop[IfExists]`, `rename`, `hasTable`, `hasColumn`), `Blueprint` (DBAL `Table` + shorthands; helpers return the DBAL `Column`, so modifiers are `setNotnull(false)`/`setDefault()`), `Migrator` (files `App/migrations/YYYY_MM_DD_HHMMSS_name.php` returning an instance — anything else in the dir is ignored; `migrations` table with batches; transaction per migration except on MySQL/Oracle).

### GraphQL (`src/Core/GraphQL/`)

- `GraphQLServer.php` — wraps `webonyx/graphql-php` `GraphQL::executeQuery` with `QueryDepth` (`GRAPHQL_MAX_DEPTH`, 10), `QueryComplexity` (`GRAPHQL_MAX_COMPLEXITY`, 500), `DisableIntrospection` unless `APP_DEBUG`, and an error formatter: internal messages masked unless debug; an `HttpException` < 500 thrown from a resolver keeps its message and adds `extensions.status` (+ `extensions.errors` for `ValidationException`). Registered as a lazy container singleton in the bootstrap (requires `App/graphql/schema.php` only when resolved).
- `GraphQLController.php` — `handle()`; POST only (no GET, no batching), registered in `App/routes/api.php` as `/graphql` → `/api/graphql`, so `ApiMiddleware` + CORS apply. Always 200 for executed operations; 400 for malformed envelopes.

### Support

- `src/Core/Support/Str.php` — `snake`, `studly`, `camel`, naive `plural`, `classBasename`; used for default table/FK names and by generators.

### View (`src/Core/View/`)

- `View.php` — thin wrapper around a Twig `Environment` with a `FilesystemLoader`. `render(string $template, array $data = []): string`. Templates live in `src/App/resources/views/`.
- `StaticSiteBuilder.php` — pre-renders `views/pages/**/*.twig` to `public/**/*.html` (`about.twig` → `about.html` → URL `/about`; `index.twig` → folder URL). `_`-prefixed files/folders are partials; segment names must match `^[A-Za-z0-9][A-Za-z0-9._-]*$`. Renders with strict variables and one variable, `page` (`url`/`template`/`output`). Each output ends with `StaticSiteBuilder::MARKER`; the builder only overwrites/deletes files carrying it (`--force` overrides), removes HTML of deleted templates, writes via temp-file + rename, and leaves unchanged files' mtime alone (ETag stability).

### Console (`src/Core/Console/Commands/`)

- `MakeControllerCommand.php` (`make:controller {name} [--api]`) — scaffolds a controller (namespace `Albert\App\Http\Controllers`) into `src/App/Http/Controllers/`; `--api` writes a REST resource controller into `Http/Controllers/Api/`.
- `MakeConsoleCommand.php` (`make:console {name}`) — scaffolds a Symfony Console command (namespace `Albert\App\Commands`) into `src/App/Commands/`.
- `RouteListCommand.php` (`route:list`) — prints all registered routes as a table.
- `MigrateCommand` (`migrate`), `MigrateRollbackCommand` (`migrate:rollback [--step=n]`), `MigrateStatusCommand` (`migrate:status`), `SetupCommand` (`setup`: `.env` from `.env.example` if missing, `storage/`, migrate).
- `MakeModelCommand` (`make:model {name} [--fields] [-m]`), `MakeMigrationCommand` (`make:migration {name} [--create=|--table=]`), `MakeMiddlewareCommand`, `MakeCrudCommand` (`make:crud {name} [--fields] [--force] [--no-routes]`: model + migration + `Api/` controller + HTML controller + `index`/`show` views + appends routes to `App/routes/web.php`/`api.php` before the closure's final `};`, adding the `use` after the last `use` line; falls back to printing the snippet). All delegate to `Core/Console/Scaffold/Scaffolder.php` (returns `[path, status]`; never overwrites without `--force`, never overwrites migrations) and `Field.php` (`--fields` parser; names `^[a-z][a-z0-9_]*$`, types whitelisted, `?` = nullable, `id`/timestamps reserved — both are interpolated into generated PHP/SQL, so keep these whitelists strict). Generated HTML is read-only (writes go through the JSON API); session/CSRF support now exists, so adding forms means following the task app pattern (web group + `{{ csrf_field() }}`), not yet done in the generator.
- `StaticBuildCommand.php` (`static:build [--force]`) — runs `StaticSiteBuilder`, prints a table, warns when a page URL matches a GET route (the HTML file wins under nginx, so the route never runs), exits non-zero on render errors/conflicts.
- Entry point is `src/bin/console` (Symfony Console `Application`). It registers the built-ins (constructing `Scaffolder` with `App/` and taking `Migrator` from the container), then globs `src/App/Commands/*.php` and auto-registers every instantiable `Albert\App\Commands\<File>` class, built through the container (constructor services are autowired). **Do not name a CLI entry point `console` directly under `src/`** — it collides case-insensitively with the `Console/` directory on this filesystem (`bin/console` sidesteps it).

### Application code (`src/App/`)

- `App/Http/Controllers/` — e.g. `HomeController.php` (demo controller; `readonly`, gets `View` injected), plus anything `make:controller` scaffolds.
- `App/Models/` — user `Albert\Core\Database\Model` subclasses: `Post.php` (open demo API), `User.php` (hashes `password` in `setAttribute()` whenever given plain text, lower-cases `email`; `password` hidden; `is_admin` not fillable), `Task.php` (example app; `user_id` not fillable — set it from the authenticated user).
- `App/Policies/TaskPolicy.php` — owner-only view/update/delete (registered in the bootstrap). Controllers turn a policy denial for another user's record into a 404, not 403.
- `App/Http/Controllers/` also holds the example app: `Auth/LoginController` (+ `LoginThrottle`), `Auth/RegisterController`, `TaskController` (HTML forms; update/toggle/delete are POSTs — no method spoofing), `AccountController` (token page; renders the new token straight from the POST with `no-store`), `DemoController` (`/demo`), `Api/TaskController`, `Api/AuthTokenController` (`POST /api/auth/token`, `GET /api/user`, `DELETE /api/auth/token`). `AccountController::ABILITIES` is the whitelist of grantable token abilities.
- `App/migrations/` — migration files: `create_posts_table` (skips if the table already exists from the removed `app:posts-table` command), `create_users_table`, `create_personal_access_tokens_table`, `create_sessions_table`, `create_tasks_table`. Existing databases need `bin/console migrate` before the session routes work.
- `App/graphql/schema.php` — returns the webonyx `Schema` (example Post queries/mutations; resolvers reuse `Validator`).
- `App/Commands/` — app console commands, auto-registered by `bin/console`: `TestCommand` (`app:test`), `CreateUserCommand` (`user:create`, password prompted hidden — never an argument), `CreateTokenCommand` (`token:create`), `DemoSeedCommand` (`demo:seed`, refuses unless `APP_DEBUG=true`; `demo@example.com` / `password123`).
- `App/routes/web.php` — the route table: a closure that receives the `Router`. `/` and `/hello/{name}` are stateless (outside any group — `HttpSecurityTest`/`ScaffoldTest` load this file into a kernel *without* auth services and only hit those). Everything else is in the "web" group `[StartSession::class, VerifyCsrfToken::class]`: `/demo`, guest-only `/login` `/register`, and behind `Authenticate`: `/logout`, `/tasks…`, `/account/tokens…`. `make:crud` appends its routes before the closure's final `};` (outside the web group).
- `App/routes/api.php` — API routes, loaded by the bootstrap inside `group('/api', …, ApiMiddleware::class)`. Stateless (never reads the session cookie → no CSRF needed). Ships the open example `resource('/posts', Api\PostController::class)`, `post('/graphql', …)`, `post('/auth/token', …)`, and a group behind `AuthenticateWithToken` with `/user`, `DELETE /auth/token` and `resource('/tasks')` (each route gets `TokenAbility` `tasks:read` or `tasks:write`).
- `App/resources/views/` — Twig templates: `welcome.twig` (rendered at runtime by `HomeController::index` for `/`), `layouts/base.twig` (static pages; rendered with strict variables, so don't add auth helpers there), `layouts/app.twig` (dynamic session pages: nav with auth state, flash, `/assets/app.css`), `auth/`, `tasks/`, `account/`, `demo/`, `pages/` (static pages built by `static:build`, e.g. `pages/about.twig` → `public/about.html`). Generated HTML in `public/` is committed output: edit the template and rebuild, never the HTML.
- `public/assets/` — `app.css` and `demo.js` (the `/demo` playground). The CSP (`default-src 'self'`) forbids inline `<script>`/`<style>`/`style=`, so all JS/CSS goes in files here; `demo.js` writes responses with `textContent` only.

### Wiring it together

- `src/bootstrap-low-level.php` — builds a fully-wired `$kernel` without handling a request (shared by HTTP and `bin/console`): loads `.env` (if present) via `vlucas/phpdotenv` with `createUnsafeImmutable` so `getenv()` sees it; registers `View` (pointed at `App/resources/views`, Twig debug = `APP_DEBUG`) and the DBAL `Connection` into the container; calls `Model::setConnection()`; registers `Migrator` and a lazy `GraphQLServer` singleton; applies `TRUSTED_PROXIES`; registers `SecurityHeadersMiddleware`, `CorsMiddleware`, then `BruteForceMiddleware` globally (plus `DatabaseStateStore` in the container); calls `AuthServiceProvider::register()` (user model `App\Models\User`, the brute-force store reused for `LoginThrottle`) and registers `TaskPolicy` + an `admin` ability on the returned Gate; loads `App/routes/web.php` against `$kernel->router()`.
- `src/bootstrap.php` = that + `$kernel->run()`. The HTTP entry point is `src/public/index.php` — **the web root is `src/public/`, never `src/`** (otherwise `.env`, `vendor/`, the SQLite DB and source are downloadable).
- `src/.env.example` — copy to `src/.env` to override defaults (`APP_DEBUG`, `DB_*`, `TRUSTED_PROXIES`, `CORS_*`, `BRUTALFORCE_*`, `GRAPHQL_*`, `SESSION_*`, `BCRYPT_ROUNDS`, `PASSWORD_HASH_ALGO`, `LOGIN_*`).

### Roadmap docs

- `src/todo.md` — 12-phase roadmap; phases 1–9 done (ORM, migrations, REST, GraphQL, generators, auth/security, example apps/demo), phases 10–12 (formal docs, packaging/deployment, presentation) not started — check this file before assuming a feature is missing or present.
- The architecture spec and Laravel research notes referenced by earlier versions of this file are not in the repo.

## Autoloading

`src/composer.json` maps a single PSR-4 prefix `Albert\` → `./` (i.e. `src/`), so `Albert\Core\Kernel` resolves to `src/Core/Kernel.php` and `Albert\App\Http\Controllers\HomeController` to `src/App/Http/Controllers/HomeController.php`. Tests use `Albert\Tests\` → `tests/`. A new class just needs a matching directory under `src/` with matching case — no `dump-autoload` needed. If you change `autoload.psr-4`, regenerate via Docker (no local `composer`/`php` in this environment): `docker run --rm -v "$PWD/src:/app" -w /app composer:2 dump-autoload`.

## Commands

All Composer commands run from `src/` (that's where `composer.json` lives, not the repo root).

```bash
cd src
composer install         # install dependencies (vendor/ is already populated in this checkout)
composer test            # phpunit, main suite (config: phpunit.xml; tests in tests/Core, tests/Http). ScaffoldTest generates a resource into a temp dir and drives it through the Kernel
composer test:security   # pen-test suite (tests/Security): every test asserts secure behaviour. NoStrayOutputTest fails if any app PHP file has bytes before `<?php` / after `?>` — a single stray newline makes every response a header-less 200
composer pentest         # black-box probe: bash tests/Security/pentest.sh [base_url], default http://localhost:8080
composer loadtest        # bash tests/Performance/loadtest.sh [-w "20 50"] [-c "10 100"] [-p "/ /x"] [-g] [-P] [-H]: in-process profile (profile.php) + ab concurrency sweep against the compose stack, with CPU/RSS sampling and a bottleneck diagnosis; restores the stack afterwards
composer analyse         # phpstan analyse (config: phpstan.neon, level 5)
composer cs-check        # phpcs (config: phpcs.xml, PSR-12; note phpcs.xml lists some dirs that no longer exist — run `vendor/bin/phpcs --standard=PSR12 Core App` directly)
composer cs-fix          # phpcbf
```

Run a single test: `vendor/bin/phpunit tests/Http/RouterTest.php`. No `php` binary is available on the host in this environment — run these via Docker, e.g. `docker run --rm -v "$PWD/src:/app" -w /app php:8.4-cli php vendor/bin/phpunit`.

## Running the app

`docker-compose.yml` (repo root) defines two services:

- `php_backend` — built from `docker/Dockerfile-php` (`php:8.5-fpm`, with `pdo_mysql`, `gd`, `zip`, and Composer), mounting `./src` at `/var/www/html`. The pool is tuned by `docker/php-fpm-pool.conf` (installed as `php-fpm.d/zz-albert-pool.conf`, so it overrides the image's `www.conf`, whose `pm.max_children = 5` would cap the app at 5 concurrent requests): `pm = dynamic`, sizes read from `FPM_MAX_CHILDREN` (50) / `FPM_START_SERVERS` (10) / `FPM_MIN_SPARE_SERVERS` (5) / `FPM_MAX_SPARE_SERVERS` (20) / `FPM_MAX_REQUESTS` (1000). Defaults are set both as Dockerfile `ENV` and in compose's `${VAR:-default}` — keep them in sync, and don't use compose's bare `- VAR` passthrough (an unset host var becomes an empty string and FPM refuses to start). These env vars don't reach the app (FPM `clear_env`). Bare `false` in an FPM ini value parses as empty — quote it (`env[X] = "false"`).
- `nginx` — mounts **only** `./src/public` (read-only) at `/var/www/html/public` plus `docker/nginx.conf` and `docker/errorFolder` (custom error pages); proxies PHP to `php_backend:9000` with `SCRIPT_FILENAME` pinned to `index.php`; serves on host port **8080**. `try_files $uri $uri.html $uri/index.html /index.php` serves pre-rendered pages without the extension. Static responses get the security headers from `nginx.conf` (keep them in sync with `SecurityHeadersMiddleware`'s defaults — static files never reach PHP), `Cache-Control: no-cache` for HTML, and `open_file_cache` (~12× static throughput on Docker Desktop bind mounts; changes visible within 2 s).

```bash
docker-compose up --build
```

`composer.json` requires `php: ^8.3`; the FPM image is 8.5. Confirm `pdo_sqlite` is present if you change the base image (the default SQLite DB needs it).

For quick manual testing without Compose:

```bash
docker run --rm -p 8000:8000 -v "$PWD/src:/app" -w /app php:8.4-cli php -S 0.0.0.0:8000 -t public bin/dev-router.php
```
