<?php

/**
 * Builds a fully-wired Kernel into $kernel without handling a request.
 * Shared by the HTTP front controller (public/index.php) and bin/console.
 */

require __DIR__ . '/vendor/autoload.php';

use Albert\App\Models\Task;
use Albert\App\Models\User;
use Albert\App\Policies\TaskPolicy;
use Albert\Core\Auth\AuthServiceProvider;
use Albert\Core\Database\Connection;
use Albert\Core\Database\Migrations\Migrator;
use Albert\Core\Database\Model;
use Albert\Core\GraphQL\GraphQLServer;
use Albert\Core\Http\Middleware\ApiMiddleware;
use Albert\Core\Http\Middleware\BruteForceMiddleware;
use Albert\Core\Http\Middleware\CorsMiddleware;
use Albert\Core\Http\Middleware\SecurityHeadersMiddleware;
use Albert\Core\Http\Request;
use Albert\Core\Http\Router;
use Albert\Core\Kernel;
use Albert\Core\Security\BruteForce\DatabaseStateStore;
use Albert\Core\View\View;
use Dotenv\Dotenv;

if (file_exists(__DIR__ . '/.env')) {
    // "Unsafe" = also calls putenv(), so the getenv() reads in Kernel/Connection
    // see .env values (the default immutable loader only fills $_ENV/$_SERVER).
    Dotenv::createUnsafeImmutable(__DIR__)->safeLoad();
}

$kernel = new Kernel();
$container = $kernel->container();

$view = new View(__DIR__ . '/App/resources/views', getenv('APP_DEBUG') === 'true');
$container->instance(View::class, $view);

$connection = Connection::fromEnv(__DIR__);
$container->instance(\Doctrine\DBAL\Connection::class, $connection);
Model::setConnection($connection);
$container->singleton(Migrator::class, fn () => new Migrator($connection, __DIR__ . '/App/migrations'));

// GraphQL: the schema file is only loaded when /api/graphql is actually hit.
$container->singleton(GraphQLServer::class, fn () => new GraphQLServer(
    require __DIR__ . '/App/graphql/schema.php',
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
    User::class,
    throttleStore: $bruteForceStore,
    view: $view,
);
$gate->policy(Task::class, TaskPolicy::class);
$gate->define('admin', fn (User $user): bool => $user->is_admin === true);

(require __DIR__ . '/App/routes/web.php')($kernel->router());

// REST API: every route in api.php lives under /api and gets JSON body parsing,
// JSON error bodies and no-store caching (see ApiMiddleware).
if (file_exists(__DIR__ . '/App/routes/api.php')) {
    $apiRoutes = require __DIR__ . '/App/routes/api.php';
    $kernel->router()->group('/api', fn (Router $router) => $apiRoutes($router), ApiMiddleware::class);
}
