<?php

/**
 * In-process profiler: times every layer of a request so you can see where the
 * per-request cost goes, without nginx/FPM/network in the way.
 *
 *   usage (from src/):  php -d opcache.enable_cli=1 tests/Performance/profile.php [iterations]
 *   normally invoked by tests/Performance/loadtest.sh inside the php_backend container.
 *
 * PHP-FPM re-runs the whole bootstrap on every request, so "bootstrap" is a real
 * per-request cost, not a one-off. Brute-force state goes to a throwaway SQLite
 * file, never to storage/database.sqlite.
 */

declare(strict_types=1);

use Albert\App\Core\Database\Connection;
use Albert\App\Core\Http\Middleware\BruteForceMiddleware;
use Albert\App\Core\Http\Middleware\SecurityHeadersMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Kernel;
use Albert\App\Core\Security\BruteForce\DatabaseStateStore;
use Albert\App\Core\View\View;

$base = dirname(__DIR__, 2);
$iterations = max(50, (int) ($argv[1] ?? 1000));

// Throwaway DB for the guard's state. putenv() before bootstrap wins over .env
// because the bootstrap's Dotenv loader is immutable.
$benchDb = sys_get_temp_dir() . '/albert-profile-' . getmypid() . '.sqlite';
putenv('DB_CONNECTION=sqlite');
putenv("DB_DATABASE={$benchDb}");
register_shutdown_function(static fn () => @unlink($benchDb));

require $base . '/vendor/autoload.php';

function boot(string $base, bool $guard): Kernel
{
    putenv('BRUTALFORCE_ENABLED=' . ($guard ? 'true' : 'false'));
    require $base . '/bootstrap-low-level.php';

    /** @var Kernel $kernel */
    return $kernel;
}

/** @return array{mean: float, p50: float, p95: float, p99: float} microseconds */
function measure(int $n, callable $fn): array
{
    for ($i = 0; $i < min(20, $n); $i++) {
        $fn($i); // warm-up: class loading, Twig template compile, first DB connect
    }

    $samples = [];
    for ($i = 0; $i < $n; $i++) {
        $t = hrtime(true);
        $fn($i);
        $samples[] = (hrtime(true) - $t) / 1000;
    }
    sort($samples);
    $at = static fn (float $q): float => $samples[min($n - 1, (int) floor($q * $n))];

    return ['mean' => array_sum($samples) / $n, 'p50' => $at(0.50), 'p95' => $at(0.95), 'p99' => $at(0.99)];
}

function request(string $uri, string $ip = '198.51.100.10'): Request
{
    return Request::create($uri, 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
}

/** Unique TEST-NET-3 address per iteration, so the guard sees first-time clients. */
function ipFor(int $i): string
{
    return sprintf('203.0.%d.%d', intdiv($i, 250) % 250, $i % 250 + 1);
}

$results = [];
$add = static function (string $group, string $label, array $r) use (&$results): void {
    $results[] = [$group, $label, $r];
};

// ---- 1. Bootstrap (runs on EVERY FPM request) -------------------------------------------
$add('bootstrap', 'full bootstrap, guard on', measure($iterations, fn () => boot($base, true)));
$add('bootstrap', 'full bootstrap, guard off', measure($iterations, fn () => boot($base, false)));
$add('bootstrap', '  new View (Twig env)', measure($iterations, fn () => new View($base . '/App/resources/views', false)));
$add('bootstrap', '  Connection::fromEnv (lazy)', measure($iterations, fn () => Connection::fromEnv($base)));
$add('bootstrap', '  Connection + first query', measure($iterations, function () use ($base) {
    Connection::fromEnv($base)->fetchOne('SELECT 1');
}));
$add('bootstrap', '  load routes (web.php)', measure($iterations, function () use ($base) {
    (require $base . '/App/routes/web.php')((new Kernel())->router());
}));

// ---- 2. Kernel::handle() per route, guard off (pure framework cost) ----------------------
$plain = boot($base, false);
foreach (['/' => 'GET / (Twig view)', '/hello/bench' => 'GET /hello/{name}', '/does-not-exist' => 'GET 404'] as $uri => $label) {
    $add('handle', $label, measure($iterations, fn () => $plain->handle(request($uri))));
}

// ---- 3. Middleware in isolation ---------------------------------------------------------
$next = static fn (Request $r): Response => new Response('ok');
$headers = new SecurityHeadersMiddleware();
$add('middleware', 'SecurityHeaders', measure($iterations, fn () => $headers->handle(request('/'), $next)));

$store = boot($base, true)->container()->get(DatabaseStateStore::class);
$guard = new BruteForceMiddleware($store, ['threshold' => 0.5, 'violation_limit' => 30, 'lock_steps' => [60, 300, 900]]);
$add('middleware', 'BruteForce, new client each time', measure($iterations, fn ($i) => $guard->handle(request('/', ipFor($i)), $next)));
$add('middleware', 'BruteForce, same client (-> lockout)', measure($iterations, fn () => $guard->handle(request('/', '198.51.100.99'), $next)));

// ---- 4. Full handle() with the guard on, as in production --------------------------------
$guarded = boot($base, true);
$add('handle', 'GET / with guard on', measure($iterations, fn ($i) => $guarded->handle(request('/', ipFor($i + 100000)))));

// ---- 5. View rendering alone -------------------------------------------------------------
$view = $plain->container()->get(View::class);
$add('view', "render('welcome.twig')", measure($iterations, fn () => $view->render('welcome.twig', ['name' => 'World'])));

// ---- Report ------------------------------------------------------------------------------
$opcache = function_exists('opcache_get_status') && opcache_get_status(false) !== false ? 'on' : 'OFF';
printf("PHP %s | opcache (cli) %s | %d iterations per row | times in microseconds\n\n", PHP_VERSION, $opcache, $iterations);
printf("%-11s %-38s %9s %9s %9s %9s\n", 'GROUP', 'MEASUREMENT', 'mean', 'p50', 'p95', 'p99');
printf("%s\n", str_repeat('-', 90));
foreach ($results as [$group, $label, $r]) {
    printf("%-11s %-38s %9.1f %9.1f %9.1f %9.1f\n", $group, $label, $r['mean'], $r['p50'], $r['p95'], $r['p99']);
}

// Estimated cost of one real FPM request = bootstrap + handle().
$byLabel = [];
foreach ($results as [, $label, $r]) {
    $byLabel[trim($label)] = $r['mean'];
}
$perRequestOn = $byLabel['full bootstrap, guard on'] + $byLabel['GET / with guard on'];
$perRequestOff = $byLabel['full bootstrap, guard off'] + $byLabel['GET / (Twig view)'];

printf("\nEstimated PHP time per FPM request for GET /:\n");
printf("  guard on : %7.1f us  -> ~%5.0f req/s per worker (CPU only)\n", $perRequestOn, 1e6 / $perRequestOn);
printf("  guard off: %7.1f us  -> ~%5.0f req/s per worker (CPU only)\n", $perRequestOff, 1e6 / $perRequestOff);

$parts = [
    'bootstrap (guard off)' => $byLabel['full bootstrap, guard off'],
    'guard DB work (on - off)' => max(0.0, $perRequestOn - $perRequestOff),
    'Twig render' => $byLabel["render('welcome.twig')"],
    'routing + pipeline + controller' => max(0.0, $byLabel['GET / (Twig view)'] - $byLabel["render('welcome.twig')"]),
];
arsort($parts);
printf("\nWhere the time goes (guard on, GET /):\n");
foreach ($parts as $name => $us) {
    printf("  %-34s %7.1f us  %5.1f%%\n", $name, $us, 100 * $us / $perRequestOn);
}
printf("\nBiggest cost: %s\n", array_key_first($parts));
printf("Peak memory: %.1f MB (worker RSS is higher; loadtest.sh measures it)\n", memory_get_peak_usage(true) / 1048576);
