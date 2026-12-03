<?php

/**
 * Builds a fully-wired Kernel into $kernel without handling a request.
 * Shared by the HTTP front controller (public/index.php) and bin/console.
 */

require __DIR__ . '/vendor/autoload.php';

use Albert\App\Models\Task;
use Albert\App\Models\User;
use Albert\App\Policies\TaskPolicy;
use Albert\App\Core\Auth\AuthServiceProvider;
use Albert\App\Core\Database\Connection;
use Albert\App\Core\Database\Migrations\Migrator;
use Albert\App\Core\Database\Model;
use Albert\App\Core\GraphQL\GraphQLServer;
use Albert\App\Core\Http\Middleware\ApiMiddleware;
use Albert\App\Core\Http\Middleware\BruteForceMiddleware;
use Albert\App\Core\Http\Middleware\CorsMiddleware;
use Albert\App\Core\Http\Middleware\SecurityHeadersMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Router;
use Albert\App\Core\Kernel;
use Albert\App\Core\Security\BruteForce\DatabaseStateStore;
use Albert\App\Core\Support\AppOverrides;
use Albert\App\Core\View\View;
use Dotenv\Dotenv;

if (file_exists(__DIR__ . '/.env')) {
    // "Unsafe" = also calls putenv(), so the getenv() reads in Kernel/Connection
    // see .env values (the default immutable loader only fills $_ENV/$_SERVER).
    Dotenv::createUnsafeImmutable(__DIR__)->safeLoad();
}

$kernel = new Kernel();
$container = $kernel->container();

// Custom/ (namespace Albert\Custom\) overrides App/ without editing it: classes,
// views, routes, migrations, GraphQL schema and commands. See App/Core/Support/AppOverrides.php.
$overrides = new AppOverrides(__DIR__ . '/App', __DIR__ . '/Custom');
$container->instance(AppOverrides::class, $overrides);
$container->setClassResolver(fn (string $class): string => $overrides->classFor($class));

$view = new View(
    $overrides->directories('resources/views'),
    getenv('APP_DEBUG') === 'true',
    ['app' => $overrides->appPath('resources/views')], // {% extends '@app/...' %} from an override
);
$container->instance(View::class, $view);

$connection = Connection::fromEnv(__DIR__);
$container->instance(\Doctrine\DBAL\Connection::class, $connection);
Model::setConnection($connection);
$container->singleton(Migrator::class, fn () => new Migrator($connection, $overrides->directories('migrations')));

// GraphQL: the schema file is only loaded when /api/graphql is actually hit.
$container->singleton(GraphQLServer::class, fn () => new GraphQLServer(
    require $overrides->file('graphql/schema.php'),
    getenv('APP_DEBUG') === 'true',
    (int) (getenv('GRAPHQL_MAX_DEPTH') ?: 10),
    (int) (getenv('GRAPHQL_MAX_COMPLEXITY') ?: 500),
));

// Only trust X-Forwarded-* from proxies you list (comma-separated IPs/CIDRs), e.g.
// TRUSTED_PROXIES=10.0.0.0/8. Without this, getClientIp() is REMOTE_ADDR, and a
// client can't spoof its IP to dodge the brute-force guard.
$trustedProxies = getenv('TRUSTED_PROXIES');
if (is_string($trustedProxies) && trim($trustedProxies) !== '') {
    Request::setTrustedProxies(
        array_map('trim', explode(',', $trustedProxies)),
        Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT
    );
}

// Middleware order: security headers outermost, so they're on 429s and 404s too.
$kernel->pushMiddleware(new SecurityHeadersMiddleware());

// CORS (CORS_* env vars, off unless CORS_ALLOWED_ORIGINS is set). Before the
// brute-force guard so a 429 still carries CORS headers and is readable by the page.
$kernel->pushMiddleware(CorsMiddleware::fromEnv());

$bruteForceStore = new DatabaseStateStore($connection);
$container->instance(DatabaseStateStore::class, $bruteForceStore);

if (getenv('BRUTALFORCE_ENABLED') !== 'false') {
    // Site-wide layer: loose defaults so normal browsing (bursts of a few requests)
    // is never blocked, but sustained floods / scanners are. BRUTALFORCE_* env vars
    // override; protect sensitive routes with BruteForceMiddleware::forScope() too.
    $kernel->pushMiddleware(new BruteForceMiddleware($bruteForceStore, array_filter([
        'threshold' => getenv('BRUTALFORCE_THRESHOLD') === false ? 0.5 : null,
        'violation_limit' => getenv('BRUTALFORCE_VIOLATIONS') === false ? 30 : null,
        'lock_steps' => getenv('BRUTALFORCE_LOCK_STEPS') === false ? [60, 300, 900] : null,
    ], fn ($value) => $value !== null)));
}

// Sessions (server-side, `sessions` table), session + bearer-token auth, Gate,
// login throttling and the Twig helpers (csrf_field(), auth_user(), can(), ...).
$gate = AuthServiceProvider::register(
    $kernel,
    $connection,
    $overrides->classFor(User::class),
    throttleStore: $bruteForceStore,
    view: $view,
);
$gate->policy(Task::class, $overrides->classFor(TaskPolicy::class));
$gate->define('admin', fn (User $user): bool => $user->is_admin === true);

// Custom route files load before App's: the router takes the first match, so a
// custom route with the same method + URI replaces the App one.
foreach ($overrides->files('routes/web.php') as $routes) {
    (require $routes)($kernel->router());
}

// REST API: every route in api.php lives under /api and gets JSON body parsing,
// JSON error bodies and no-store caching (see ApiMiddleware).
$apiRouteFiles = array_map(fn (string $file) => require $file, $overrides->files('routes/api.php'));
if ($apiRouteFiles !== []) {
    $kernel->router()->group('/api', function (Router $router) use ($apiRouteFiles): void {
        foreach ($apiRouteFiles as $routes) {
            $routes($router);
        }
    }, ApiMiddleware::class);
}
