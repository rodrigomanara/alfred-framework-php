<?php

namespace Albert\App\Core\Session;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use InvalidArgumentException;
use JsonException;

/**
 * Sessions in the `sessions` table (migration App/migrations/..._create_sessions_table.php).
 *
 * Rows are keyed by SHA-256 of the session id, never the id itself: someone who
 * can read the table (backup, SQL injection elsewhere, a replica) can't replay a
 * live session cookie from it.
 */
class DatabaseSessionStore implements SessionStore
{
    public function __construct(
        private readonly Connection $connection,
        private readonly string $table = 'sessions',
        private readonly ?\Closure $clock = null,
    ) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table)) {
            throw new InvalidArgumentException("Invalid table name [$table].");
        }
    }

    public function read(string $id, int $maxIdleSeconds): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT payload, last_activity FROM {$this->table} WHERE id = ?",
            [self::key($id)]
        );

        if ($row === false || (int) $row['last_activity'] < $this->now() - $maxIdleSeconds) {
            return null;
        }

        try {
            $data = json_decode((string) $row['payload'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($data) ? ['data' => $data, 'last_activity' => (int) $row['last_activity']] : null;
    }

    public function write(string $id, array $data, int $now): void
    {
        $values = ['payload' => json_encode($data, JSON_THROW_ON_ERROR), 'last_activity' => $now];
        $key = self::key($id);

        if ($this->connection->update($this->table, $values, ['id' => $key]) > 0) {
            return;
        }

        try {
            $this->connection->insert($this->table, ['id' => $key] + $values);
        } catch (UniqueConstraintViolationException) {
            // A concurrent request created it first (or MySQL reported 0 changed rows
            // for an identical UPDATE): the row exists, so update it.
            $this->connection->update($this->table, $values, ['id' => $key]);
        }
    }

    public function destroy(string $id): void
    {
        $this->connection->delete($this->table, ['id' => self::key($id)]);
    }

    public function gc(int $maxIdleSeconds, int $now): void
    {
        $this->connection->executeStatement(
            "DELETE FROM {$this->table} WHERE last_activity < ?",
            [$now - $maxIdleSeconds]
        );
    }

    private static function key(string $id): string
    {
        return hash('sha256', $id);
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
