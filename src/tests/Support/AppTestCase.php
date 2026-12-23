<?php

namespace Albert\Tests\Support;

use Albert\App\Models\Task;
use Albert\App\Models\User;
use Albert\App\Policies\TaskPolicy;
use Albert\App\Core\Auth\AuthServiceProvider;
use Albert\App\Core\Auth\Gate;
use Albert\App\Core\Database\Migrations\Migrator;
use Albert\App\Core\Database\Model;
use Albert\App\Core\Http\Middleware\ApiMiddleware;
use Albert\App\Core\Http\Middleware\SecurityHeadersMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Router;
use Albert\App\Core\Kernel;
use Albert\App\Core\Session\SessionConfig;
use Albert\App\Core\View\View;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

/**
 * Boots the real application (web + api routes, auth, sessions, policies) the
 * way bootstrap-low-level.php does, against an in-memory SQLite database, and
 * drives it like a browser: cookies are kept between requests.
 */
abstract class AppTestCase extends TestCase
{
    protected Kernel $kernel;

    protected Connection $connection;

    protected Gate $gate;

    /** @var array<string, string> */
    protected array $cookies = [];

    protected function setUp(): void
    {
        putenv('APP_DEBUG');
        putenv('BCRYPT_ROUNDS=10');

        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('PRAGMA foreign_keys = ON');
        (new Migrator($this->connection, dirname(__DIR__, 2) . '/App/migrations'))->migrate();
        Model::setConnection($this->connection);

        $this->kernel = new Kernel();
        $view = new View(dirname(__DIR__, 2) . '/App/resources/views');
        $this->kernel->container()->instance(View::class, $view);
        $this->kernel->pushMiddleware(new SecurityHeadersMiddleware());

        $this->gate = AuthServiceProvider::register(
            $this->kernel,
            $this->connection,
            User::class,
            sessionConfig: new SessionConfig(lottery: [0, 100]),
            view: $view,
        );
        $this->gate->policy(Task::class, TaskPolicy::class);

        (require dirname(__DIR__, 2) . '/App/routes/web.php')($this->kernel->router());
        $apiRoutes = require dirname(__DIR__, 2) . '/App/routes/api.php';
        $this->kernel->router()->group('/api', fn (Router $router) => $apiRoutes($router), ApiMiddleware::class);
    }

    protected function tearDown(): void
    {
        putenv('BCRYPT_ROUNDS');
    }

    /** Browser-like request: sends the cookie jar, stores Set-Cookie. */
    protected function send(string $method, string $uri, array $form = [], array $server = []): Response
    {
        $request = Request::create($uri, $method, $form, $this->cookies, [], $server + ['REMOTE_ADDR' => '203.0.113.7']);
        $response = $this->kernel->handle($request);

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $response;
    }

    protected function get(string $uri, array $server = []): Response
    {
        return $this->send('GET', $uri, [], $server);
    }

    /** POSTs a form with the CSRF token from $page (or a fresh GET of $tokenFrom). */
    protected function post(string $uri, array $form = [], string $tokenFrom = '/login', array $server = []): Response
    {
        $form += ['_token' => $this->csrfToken($tokenFrom)];

        return $this->send('POST', $uri, $form, $server);
    }

    protected function csrfToken(string $page = '/login'): string
    {
        $html = (string) $this->get($page)->getContent();
        $this->assertMatchesRegularExpression('/name="_token" value="([a-f0-9]{64})"/', $html, "No CSRF field on {$page}");
        preg_match('/name="_token" value="([a-f0-9]{64})"/', $html, $m);

        return $m[1];
    }

    /** JSON API call. */
    protected function api(string $method, string $uri, ?array $json = null, ?string $token = null): Response
    {
        $server = ['HTTP_ACCEPT' => 'application/json', 'REMOTE_ADDR' => '203.0.113.7'];
        if ($json !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        }

        return $this->kernel->handle(Request::create($uri, $method, [], [], [], $server, $json === null ? null : json_encode($json)));
    }

    protected function json(Response $response): mixed
    {
        return json_decode((string) $response->getContent(), true);
    }

    protected function createUser(string $email = 'alice@example.com', string $password = 'correct horse', string $name = 'Alice'): User
    {
        return User::create(['name' => $name, 'email' => $email, 'password' => $password]);
    }

    protected function login(string $email = 'alice@example.com', string $password = 'correct horse'): Response
    {
        return $this->post('/login', ['email' => $email, 'password' => $password]);
    }

    protected function sessionCookie(): ?string
    {
        return $this->cookies['albert_session'] ?? null;
    }
}
