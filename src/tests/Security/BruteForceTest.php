<?php

namespace Albert\Tests\Security;

use Albert\App\Core\Http\Middleware\BruteForceMiddleware;
use Albert\App\Core\Http\Middleware\SecurityHeadersMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Kernel;
use Albert\App\Core\Security\BruteForce\DatabaseStateStore;
use BrutalForce\Cache\StateStoreInterface;
use BrutalForce\Time\ClockInterface;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Psr\Log\AbstractLogger;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class FakeClock implements ClockInterface
{
    public function __construct(public int $now = 1_700_000_000)
    {
    }

    public function now(): int
    {
        return $this->now;
    }
}

/**
 * Brute-force layer (rmanara/brutalforce via BruteForceMiddleware), driven through
 * the real Kernel with a fake clock and an in-memory SQLite state store.
 */
#[Group('security')]
class BruteForceTest extends TestCase
{
    private const LIMIT = 5;

    private FakeClock $clock;

    private DatabaseStateStore $store;

    protected function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->store = new DatabaseStateStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
    }

    private function kernel(?StateStoreInterface $store = null): Kernel
    {
        $kernel = new Kernel();
        $kernel->pushMiddleware(new SecurityHeadersMiddleware());
        $kernel->pushMiddleware(new BruteForceMiddleware(
            $store ?? $this->store,
            ['threshold' => 0.5, 'violation_limit' => self::LIMIT, 'lock_steps' => [60, 120]],
            'test',
            $this->clock
        ));
        $kernel->router()->post('/login', fn () => 'login attempt');

        return $kernel;
    }

    private function attempt(Kernel $kernel, string $ip = '203.0.113.7', array $headers = [], string $uri = '/login'): int
    {
        // A fresh Request each time with no cookies: a bot that never keeps a session.
        $request = Request::create($uri, 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $kernel->handle($request)->getStatusCode();
    }

    public function test_rapid_attempts_without_cookies_get_locked_out(): void
    {
        $kernel = $this->kernel();
        $statuses = [];
        for ($i = 0; $i < self::LIMIT + 2; $i++) {
            $statuses[] = $this->attempt($kernel);
        }

        $this->assertSame(200, $statuses[0]);
        $this->assertContains(429, $statuses, 'Rapid cookie-less attempts were never blocked: ' . implode(',', $statuses));
        $this->assertSame(429, end($statuses));
    }

    public function test_lockout_response_is_well_formed(): void
    {
        $kernel = $this->kernel();
        for ($i = 0; $i < self::LIMIT; $i++) {
            $this->attempt($kernel);
        }

        $response = $kernel->handle(Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR' => '203.0.113.7']));

        $this->assertSame(429, $response->getStatusCode());
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), 'Security headers missing on 429');
        $this->assertStringNotContainsString('login attempt', (string) $response->getContent());
    }

    public function test_lockout_survives_a_new_store_instance_per_request(): void
    {
        // Simulates separate PHP-FPM requests: state must live in the DB, not in memory.
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        for ($i = 0; $i < self::LIMIT + 1; $i++) {
            $status = $this->attempt($this->kernel(new DatabaseStateStore($connection)));
        }

        $this->assertSame(429, $status);
    }

    public function test_other_clients_are_not_affected(): void
    {
        $kernel = $this->kernel();
        for ($i = 0; $i < self::LIMIT + 1; $i++) {
            $this->attempt($kernel, '203.0.113.7');
        }

        $this->assertSame(200, $this->attempt($kernel, '198.51.100.20'));
    }

    public function test_spoofed_forwarded_for_does_not_evade_lockout_without_trusted_proxy(): void
    {
        $kernel = $this->kernel();
        for ($i = 0; $i < self::LIMIT + 1; $i++) {
            $status = $this->attempt($kernel, '203.0.113.7', ['X-Forwarded-For' => "10.9.9.$i"]);
        }

        $this->assertSame(429, $status, 'Rotating X-Forwarded-For gave the attacker a fresh bucket');
    }

    public function test_rotating_left_most_forwarded_for_behind_trusted_proxy_does_not_evade_lockout(): void
    {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        $kernel = $this->kernel();

        for ($i = 0; $i < self::LIMIT + 1; $i++) {
            // The proxy appends the real client (203.0.113.7); the left part is attacker-controlled.
            $status = $this->attempt($kernel, '10.0.0.1', ['X-Forwarded-For' => "1.2.3.$i, 203.0.113.7"]);
        }

        $this->assertSame(429, $status);
    }

    public function test_unmatched_urls_are_guarded_too(): void
    {
        $kernel = $this->kernel();
        $statuses = [];
        for ($i = 0; $i < self::LIMIT + 1; $i++) {
            $statuses[] = $this->attempt($kernel, '203.0.113.7', [], "/wp-login-$i.php");
        }

        $this->assertSame(429, end($statuses), 'Directory scanning (404s) bypassed the guard');
    }

    public function test_human_paced_requests_are_never_blocked(): void
    {
        $kernel = $this->kernel();
        for ($i = 0; $i < 40; $i++) {
            $this->clock->now += 3;
            $this->assertSame(200, $this->attempt($kernel), "Request #$i at a 3s pace was blocked");
        }
    }

    public function test_lockout_expires(): void
    {
        $kernel = $this->kernel();
        for ($i = 0; $i < self::LIMIT + 1; $i++) {
            $this->attempt($kernel);
        }
        $this->assertSame(429, $this->attempt($kernel));

        $this->clock->now += 61;
        $this->assertSame(200, $this->attempt($kernel));
    }

    public function test_scopes_keep_separate_budgets(): void
    {
        $kernel = $this->kernel();
        for ($i = 0; $i < self::LIMIT + 1; $i++) {
            $this->attempt($kernel);
        }

        $other = new Kernel();
        $other->pushMiddleware(BruteForceMiddleware::forScope($this->store, 'checkout'));
        $other->router()->post('/login', fn () => 'ok');

        $this->assertSame(200, $this->attempt($other));
    }

    public function test_broken_state_store_fails_open(): void
    {
        $broken = new class implements StateStoreInterface {
            public function get(string $clientKey, string $key)
            {
                throw new RuntimeException('db down');
            }

            public function set(string $clientKey, string $key, $value): void
            {
                throw new RuntimeException('db down');
            }

            public function remove(string $clientKey, string $key): void
            {
                throw new RuntimeException('db down');
            }
        };

        $previous = ini_set('error_log', '/dev/null');
        try {
            $this->assertSame(200, $this->attempt($this->kernel($broken)));
        } finally {
            ini_set('error_log', (string) $previous);
        }
    }

    public function test_each_request_writes_its_state_in_a_single_statement(): void
    {
        // The library calls set() 3-5 times per request; each used to be its own
        // auto-committed write. Now they're buffered and flushed as one upsert.
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $sql = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    $this->sql[] = (string) $context['sql'];
                }
            }
        };
        $connection = DriverManager::getConnection(
            ['driver' => 'pdo_sqlite', 'memory' => true],
            (new Configuration())->setMiddlewares([new LoggingMiddleware($logger)])
        );

        for ($i = 0; $i < self::LIMIT + 2; $i++) {
            $logger->sql = [];
            $this->attempt($this->kernel(new DatabaseStateStore($connection)));
            $writes = array_filter($logger->sql, fn (string $sql) => preg_match('/^\s*(INSERT|UPDATE|DELETE)/i', $sql) === 1);

            $this->assertLessThanOrEqual(2, count($writes), "request $i wrote: " . implode(' | ', $writes));
            $this->assertNotEmpty($writes, "request $i persisted no state");
        }
        $this->assertSame(429, $this->attempt($this->kernel(new DatabaseStateStore($connection))));
    }

    public function test_buffered_state_is_persisted_when_the_store_is_destroyed(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $store = new DatabaseStateStore($connection);
        $store->set('client', 'lock_until', 123);
        $store->set('client', 'violations', 4);
        $store->remove('client', 'violations');
        unset($store); // no explicit flush(): the destructor is the safety net

        $fresh = new DatabaseStateStore($connection);
        $this->assertSame(123, $fresh->get('client', 'lock_until'));
        $this->assertNull($fresh->get('client', 'violations'));
    }
}
