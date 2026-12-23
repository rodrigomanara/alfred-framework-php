<?php

namespace Albert\Tests\Core;

use Albert\App\Core\Session\ArraySessionStore;
use Albert\App\Core\Session\DatabaseSessionStore;
use Albert\App\Core\Session\Session;
use Albert\App\Core\Session\SessionConfig;
use Albert\App\Core\Session\SessionManager;
use Albert\App\Core\Database\Migrations\Migrator;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SessionTest extends TestCase
{
    private int $now = 1_000_000;

    private function manager(?ArraySessionStore $store = null): SessionManager
    {
        return new SessionManager(
            $store ?? new ArraySessionStore(fn () => $this->now),
            new SessionConfig(lifetimeMinutes: 10, lottery: [0, 100]),
            fn () => $this->now
        );
    }

    public function test_unknown_or_malformed_ids_get_a_fresh_id(): void
    {
        $manager = $this->manager();

        foreach ([null, '', 'attacker-chosen', str_repeat('a', 64), ['array']] as $id) {
            $session = $manager->load($id);
            $this->assertFalse($session->existed());
            $this->assertNotSame($id, $session->id());
            $this->assertTrue(Session::isValidId($session->id()));
        }
    }

    public function test_empty_sessions_are_never_written(): void
    {
        $store = new ArraySessionStore(fn () => $this->now);
        $manager = $this->manager($store);

        $manager->save($manager->load(null));

        $this->assertSame([], $store->ids());
    }

    public function test_round_trip_and_idle_expiry(): void
    {
        $manager = $this->manager();
        $session = $manager->load(null);
        $session->put('answer', 42);
        $manager->save($session);

        $loaded = $manager->load($session->id());
        $this->assertTrue($loaded->existed());
        $this->assertSame(42, $loaded->get('answer'));

        $this->now += 601;
        $this->assertFalse($manager->load($session->id())->existed(), 'idle longer than the lifetime');
    }

    public function test_flash_data_lives_for_one_request(): void
    {
        $manager = $this->manager();
        $session = $manager->load(null);
        $session->put('keep', true);
        $session->flash('status', 'Saved!');
        $this->assertSame('Saved!', $session->getFlash('status'), 'readable in the same request');
        $manager->save($session);

        $next = $manager->load($session->id());
        $this->assertSame('Saved!', $next->getFlash('status'));
        $this->assertArrayNotHasKey('_flash', $next->all());
        $manager->save($next);

        $this->assertNull($manager->load($session->id())->getFlash('status'));
    }

    public function test_reflash_keeps_flash_for_another_request(): void
    {
        $manager = $this->manager();
        $session = $manager->load(null);
        $session->put('x', 1);
        $session->flash('status', 'hi');
        $manager->save($session);

        $second = $manager->load($session->id());
        $second->reflash();
        $manager->save($second);

        $this->assertSame('hi', $manager->load($session->id())->getFlash('status'));
    }

    public function test_regenerate_moves_data_and_destroys_the_old_id(): void
    {
        $store = new ArraySessionStore(fn () => $this->now);
        $manager = $this->manager($store);
        $session = $manager->load(null);
        $session->put('user', 7);
        $manager->save($session);
        $old = $session->id();

        $session = $manager->load($old);
        $session->regenerate();
        $manager->save($session);

        $this->assertNotSame($old, $session->id());
        $this->assertFalse($manager->load($old)->existed(), 'old id is dead');
        $this->assertSame(7, $manager->load($session->id())->get('user'));
        $this->assertSame([$session->id()], $store->ids());
    }

    public function test_invalidate_drops_everything(): void
    {
        $store = new ArraySessionStore(fn () => $this->now);
        $manager = $this->manager($store);
        $session = $manager->load(null);
        $session->put('user', 7);
        $manager->save($session);

        $session = $manager->load($session->id());
        $session->invalidate();
        $manager->save($session);

        $this->assertSame([], $store->ids());
    }

    public function test_csrf_token_is_stable_until_regenerated(): void
    {
        $session = new Session(Session::generateId());
        $token = $session->token();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $this->assertSame($token, $session->token());
        $this->assertNotSame($token, $session->regenerateToken());
    }

    public function test_untouched_sessions_are_only_rewritten_after_the_touch_interval(): void
    {
        $writes = 0;
        $store = new class (fn () => $this->now, $writes) extends ArraySessionStore {
            public function __construct(\Closure $clock, private int &$writes)
            {
                parent::__construct($clock);
            }

            public function write(string $id, array $data, int $now): void
            {
                $this->writes++;
                parent::write($id, $data, $now);
            }
        };
        $manager = $this->manager($store);

        $session = $manager->load(null);
        $session->put('a', 1);
        $manager->save($session);
        $this->assertSame(1, $writes);

        $manager->save($manager->load($session->id()));
        $this->assertSame(1, $writes, 'nothing changed: no write');

        $this->now += 61;
        $manager->save($manager->load($session->id()));
        $this->assertSame(2, $writes, 'last_activity refreshed');
    }

    public function test_database_store_keys_rows_by_hash(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        (new Migrator($connection, dirname(__DIR__, 2) . '/App/migrations'))->migrate();
        $store = new DatabaseSessionStore($connection, 'sessions', fn () => $this->now);
        $id = Session::generateId();

        $store->write($id, ['a' => 1], $this->now);
        $store->write($id, ['a' => 2], $this->now);

        $this->assertSame(['data' => ['a' => 2], 'last_activity' => $this->now], $store->read($id, 600));
        $this->assertSame(hash('sha256', $id), $connection->fetchOne('SELECT id FROM sessions'));
        $this->assertFalse((bool) $connection->fetchOne('SELECT COUNT(*) FROM sessions WHERE id = ?', [$id]));

        $this->now += 601;
        $this->assertNull($store->read($id, 600));
        $store->gc(600, $this->now);
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM sessions'));
    }

    public function test_config_rejects_unsafe_values(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SessionConfig(sameSite: 'none');
    }

    public function test_cookie_name_gets_host_prefix_on_https(): void
    {
        $config = new SessionConfig();

        $this->assertSame('albert_session', $config->cookieName(false));
        $this->assertSame('__Host-albert_session', $config->cookieName(true));
    }
}
