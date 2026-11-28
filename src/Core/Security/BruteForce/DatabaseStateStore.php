<?php

namespace Albert\Core\Security\BruteForce;

use BrutalForce\Cache\StateStoreInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Server-side state for rmanara/brutalforce, persisted through the framework's
 * DBAL connection (SQLite by default, MySQL/Postgres via DB_*).
 *
 * Why not the library's default SessionStore: that keeps the lockout in the
 * client's own PHP session, so a bot that simply drops the session cookie gets
 * a clean slate on every request and is never blocked. State here is keyed by
 * the client key the middleware derives (scope + client IP) instead.
 *
 * For several app servers either point every node at the same SQL database or
 * hand the middleware the library's RedisStore, which implements the same interface.
 */
class DatabaseStateStore implements StateStoreInterface
{
    /** @var array<string, array<string, mixed>> per-client read cache for the current request */
    private array $cache = [];

    private bool $tableReady = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $table = 'brutalforce_state',
        private readonly int $retentionSeconds = 86400,
    ) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)) {
            throw new \InvalidArgumentException("Invalid table name [$table].");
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

        $row = ['value' => json_encode($value, JSON_THROW_ON_ERROR), 'updated_at' => time()];
        $where = ['client_key' => $clientKey, 'name' => $key];

        if ($this->connection->update($this->table, $row, $where) > 0) {
            return;
        }

        try {
            $this->connection->insert($this->table, $where + $row);
        } catch (UniqueConstraintViolationException) {
            // Concurrent request inserted first, or MySQL reported 0 rows for an
            // unchanged value: the row exists, so update it.
            $this->connection->update($this->table, $row, $where);
        }
    }

    public function remove(string $clientKey, string $key): void
    {
        $this->load($clientKey);
        unset($this->cache[$clientKey][$key]);

        $this->connection->delete($this->table, ['client_key' => $clientKey, 'name' => $key]);
    }

    /** Deletes state for clients that haven't been seen within the retention window. */
    public function prune(): int
    {
        $this->ensureTable();

        return (int) $this->connection->executeStatement(
            "DELETE FROM {$this->table} WHERE updated_at < ?",
            [time() - $this->retentionSeconds]
        );
    }

    /** @return array<string, mixed> */
    private function load(string $clientKey): array
    {
        if (isset($this->cache[$clientKey])) {
            return $this->cache[$clientKey];
        }

        $this->ensureTable();

        $rows = $this->connection->fetchAllKeyValue(
            "SELECT name, value FROM {$this->table} WHERE client_key = ?",
            [$clientKey]
        );

        $state = [];
        foreach ($rows as $name => $json) {
            $state[$name] = json_decode((string) $json, true);
        }

        return $this->cache[$clientKey] = $state;
    }

    private function ensureTable(): void
    {
        if ($this->tableReady) {
            return;
        }

        $this->connection->executeStatement(
            "CREATE TABLE IF NOT EXISTS {$this->table} (
                client_key VARCHAR(191) NOT NULL,
                name VARCHAR(64) NOT NULL,
                value TEXT NOT NULL,
                updated_at INTEGER NOT NULL,
                PRIMARY KEY (client_key, name)
            )"
        );

        $this->tableReady = true;

        // Opportunistic GC (~1% of requests) so per-IP rows don't accumulate forever.
        if (random_int(1, 100) === 1) {
            $this->prune();
        }
    }
}
