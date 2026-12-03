<?php

namespace Albert\App\Core\Security\BruteForce;

use BrutalForce\Cache\StateStoreInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use Throwable;

/**
 * Server-side state for rmanara/brutalforce, persisted through the framework's
 * DBAL connection (SQLite by default, MySQL/Postgres via DB_*).
 *
 * Why not the library's default SessionStore: that keeps the lockout in the
 * client's own PHP session, so a bot that simply drops the session cookie gets
 * a clean slate on every request and is never blocked. State here is keyed by
 * the client key the middleware derives (scope + client IP) instead.
 *
 * Writes are buffered: the library calls set() 3-5 times per request, and each
 * one used to be its own auto-committed statement (on SQLite: its own write lock
 * and fsync). Changes now stay in memory until flush(), which writes them all in
 * one batched upsert. BruteForceMiddleware flushes right after the guard decides,
 * before the app runs; the destructor flushes anything left as a safety net.
 *
 * For several app servers either point every node at the same SQL database or
 * hand the middleware the library's RedisStore, which implements the same interface.
 */
class DatabaseStateStore implements StateStoreInterface
{
    /** @var array<string, array<string, mixed>> per-client state for the current request */
    private array $cache = [];

    /** @var array<string, array<string, bool>> client => key => true (set) / false (removed) */
    private array $dirty = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly string $table = 'brutalforce_state',
        private readonly int $retentionSeconds = 86400,
    ) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)) {
            throw new \InvalidArgumentException("Invalid table name [$table].");
        }
    }

    public function __destruct()
    {
        try {
            $this->flush();
        } catch (Throwable $e) {
            error_log('[DatabaseStateStore] could not persist brute-force state: ' . $e->getMessage());
        }
    }

    public function get(string $clientKey, string $key)
    {
        return $this->load($clientKey)[$key] ?? null;
    }

    public function set(string $clientKey, string $key, $value): void
    {
        $this->load($clientKey);
        $this->cache[$clientKey][$key] = $value;
        $this->dirty[$clientKey][$key] = true;
    }

    public function remove(string $clientKey, string $key): void
    {
        $this->load($clientKey);
        unset($this->cache[$clientKey][$key]);
        $this->dirty[$clientKey][$key] = false;
    }

    /** Writes every buffered change: one upsert (plus one delete if keys were removed) per client. */
    public function flush(): void
    {
        if ($this->dirty === []) {
            return;
        }

        $dirty = $this->dirty;
        $this->dirty = [];
        $now = time();

        $write = function () use ($dirty, $now): void {
            foreach ($dirty as $clientKey => $keys) {
                $rows = [];
                $removed = [];
                foreach ($keys as $key => $isSet) {
                    if ($isSet) {
                        $rows[$key] = json_encode($this->cache[$clientKey][$key], JSON_THROW_ON_ERROR);
                    } else {
                        $removed[] = $key;
                    }
                }

                if ($rows !== []) {
                    $this->upsert($clientKey, $rows, $now);
                }
                if ($removed !== []) {
                    $this->connection->executeStatement(
                        "DELETE FROM {$this->table} WHERE client_key = ? AND name IN ("
                            . implode(', ', array_fill(0, count($removed), '?')) . ')',
                        [$clientKey, ...$removed]
                    );
                }
            }
        };

        try {
            $this->withTable($write);
        } catch (Throwable $e) {
            $this->dirty = array_replace_recursive($dirty, $this->dirty); // keep them for a retry
            throw $e;
        }

        // Opportunistic GC (~1% of flushes) so per-IP rows don't accumulate forever.
        if (random_int(1, 100) === 1) {
            $this->prune();
        }
    }

    /** Deletes state for clients that haven't been seen within the retention window. */
    public function prune(): int
    {
        return $this->withTable(fn (): int => (int) $this->connection->executeStatement(
            "DELETE FROM {$this->table} WHERE updated_at < ?",
            [time() - $this->retentionSeconds]
        ));
    }

    /** @return array<string, mixed> */
    private function load(string $clientKey): array
    {
        if (isset($this->cache[$clientKey])) {
            return $this->cache[$clientKey];
        }

        $rows = $this->withTable(fn (): array => $this->connection->fetchAllKeyValue(
            "SELECT name, value FROM {$this->table} WHERE client_key = ?",
            [$clientKey]
        ));

        $state = [];
        foreach ($rows as $name => $json) {
            $state[$name] = json_decode((string) $json, true);
        }

        return $this->cache[$clientKey] = $state;
    }

    /**
     * @param array<string, string> $rows name => JSON value
     */
    private function upsert(string $clientKey, array $rows, int $now): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $conflict = match (true) {
            $platform instanceof SqlitePlatform, $platform instanceof PostgreSQLPlatform =>
                ' ON CONFLICT (client_key, name) DO UPDATE'
                    . ' SET value = excluded.value, updated_at = excluded.updated_at',
            $platform instanceof AbstractMySQLPlatform =>
                ' ON DUPLICATE KEY UPDATE value = VALUES(value), updated_at = VALUES(updated_at)',
            default => null,
        };

        if ($conflict === null) {
            $this->connection->transactional(function () use ($clientKey, $rows, $now): void {
                foreach ($rows as $name => $json) {
                    $this->updateOrInsert($clientKey, $name, $json, $now);
                }
            });

            return;
        }

        $params = [];
        foreach ($rows as $name => $json) {
            array_push($params, $clientKey, $name, $json, $now);
        }

        $this->connection->executeStatement(
            "INSERT INTO {$this->table} (client_key, name, value, updated_at) VALUES "
                . implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?)'))
                . $conflict,
            $params
        );
    }

    /** Portable fallback for platforms without an upsert statement. */
    private function updateOrInsert(string $clientKey, string $name, string $json, int $now): void
    {
        $row = ['value' => $json, 'updated_at' => $now];
        $where = ['client_key' => $clientKey, 'name' => $name];

        if ($this->connection->update($this->table, $row, $where) > 0) {
            return;
        }

        try {
            $this->connection->insert($this->table, $where + $row);
        } catch (UniqueConstraintViolationException) {
            $this->connection->update($this->table, $row, $where);
        }
    }

    /**
     * Runs $query, creating the table and retrying once if it doesn't exist yet. Cheaper
     * than issuing CREATE TABLE IF NOT EXISTS on every request.
     *
     * @template T
     * @param callable(): T $query
     * @return T
     */
    private function withTable(callable $query): mixed
    {
        try {
            return $query();
        } catch (TableNotFoundException) {
            $this->connection->executeStatement(
                "CREATE TABLE IF NOT EXISTS {$this->table} (
                    client_key VARCHAR(191) NOT NULL,
                    name VARCHAR(64) NOT NULL,
                    value TEXT NOT NULL,
                    updated_at INTEGER NOT NULL,
                    PRIMARY KEY (client_key, name)
                )"
            );

            return $query();
        }
    }
}
