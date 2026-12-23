<?php

namespace Albert\App\Core\Database;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use SensitiveParameter;

/**
 * Runs on every new SQLite connection (only when one is actually opened; DBAL connects lazily).
 *
 * - journal_mode=WAL: readers no longer block the writer (and vice versa), so concurrent
 *   PHP-FPM workers don't serialise on every request. Persistent in the DB file.
 * - synchronous=NORMAL: safe with WAL (no corruption); a commit is not fsync'd until the
 *   next checkpoint, so a power loss/OS crash can drop the last few transactions, an app
 *   crash cannot. This is what makes small writes cheap.
 * - busy_timeout: wait up to N ms for a lock instead of PDO's 60 s default, so overload
 *   surfaces as an error (and the brute-force guard fails open) rather than a hung worker.
 */
final class SqlitePragmas implements Middleware
{
    public function __construct(private readonly int $busyTimeoutMs = 5000)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        $busyTimeoutMs = $this->busyTimeoutMs;

        return new class ($driver, $busyTimeoutMs) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly int $busyTimeoutMs)
            {
                parent::__construct($driver);
            }

            public function connect(
                #[SensitiveParameter]
                array $params
            ): DriverConnection {
                $connection = parent::connect($params);

                // busy_timeout first, so switching to WAL itself waits for other writers.
                $connection->exec('PRAGMA busy_timeout = ' . $this->busyTimeoutMs);
                $connection->query('PRAGMA journal_mode = WAL');
                $connection->exec('PRAGMA synchronous = NORMAL');

                return $connection;
            }
        };
    }
}
