<?php

namespace Albert\App\Core\Database\Migrations;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Schema\Table;
use RuntimeException;
use Throwable;

/**
 * Runs Migration files from one or more directories and records them in the `migrations`
 * table (name + batch). Each `migrate` run is one batch; `rollback` undoes the
 * latest batch(es) in reverse order.
 *
 * Each migration runs in a transaction where the database supports transactional
 * DDL (SQLite, Postgres, SQL Server). MySQL/Oracle commit DDL implicitly, so a
 * migration that fails half-way there must be fixed up by hand.
 */
class Migrator
{
    public const TABLE = 'migrations';

    /** Same shape make:migration writes; anything else in the directory is ignored. */
    private const FILE_PATTERN = '/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.php$/D';

    /** @var list<string> */
    private readonly array $paths;

    /**
     * @param string|list<string> $path migration directories, highest priority first:
     *        a file name found in an earlier directory replaces the same name in later ones
     */
    public function __construct(private readonly Connection $connection, string|array $path)
    {
        $this->paths = array_values((array) $path);
    }

    /** @return list<string> migration names (file names without .php), in run order */
    public function files(): array
    {
        return array_keys($this->locate());
    }

    /** @return array<string, string> name => file, sorted by name */
    private function locate(): array
    {
        $files = [];
        foreach ($this->paths as $path) {
            if (!is_dir($path)) {
                continue;
            }
            foreach (scandir($path) ?: [] as $file) {
                if (preg_match(self::FILE_PATTERN, $file)) {
                    $files[substr($file, 0, -4)] ??= $path . '/' . $file;
                }
            }
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /** @return array<string, int> ran migration name => batch */
    public function ran(): array
    {
        $this->ensureRepository();

        $rows = $this->connection->fetchAllAssociative(
            'SELECT migration, batch FROM ' . self::TABLE . ' ORDER BY batch, migration'
        );

        return array_column($rows, 'batch', 'migration');
    }

    /** @return list<string> */
    public function pending(): array
    {
        $ran = $this->ran();

        return array_values(array_filter($this->files(), fn (string $name) => !isset($ran[$name])));
    }

    /**
     * Runs every pending migration as one new batch.
     *
     * @param callable(string): void|null $onRun called after each migration with its name
     * @return list<string> names that ran
     */
    public function migrate(?callable $onRun = null): array
    {
        $pending = $this->pending();

        if ($pending === []) {
            return [];
        }

        $batch = (int) $this->connection->fetchOne('SELECT MAX(batch) FROM ' . self::TABLE) + 1;

        foreach ($pending as $name) {
            $this->runInTransaction(function () use ($name, $batch): void {
                $this->load($name)->up(new Schema($this->connection));
                $this->connection->insert(self::TABLE, ['migration' => $name, 'batch' => $batch]);
            }, $name, 'up');

            if ($onRun !== null) {
                $onRun($name);
            }
        }

        return $pending;
    }

    /**
     * Reverts the last $steps batches, newest migration first.
     *
     * @param callable(string): void|null $onRun
     * @return list<string> names that were rolled back
     */
    public function rollback(int $steps = 1, ?callable $onRun = null): array
    {
        $ran = $this->ran();

        if ($ran === []) {
            return [];
        }

        $batches = array_values(array_unique($ran));
        rsort($batches);
        $targets = array_slice($batches, 0, max(1, $steps));

        $names = array_keys(array_filter($ran, fn (int|string $batch) => in_array((int) $batch, $targets, false)));
        rsort($names, SORT_STRING);

        foreach ($names as $name) {
            $this->runInTransaction(function () use ($name): void {
                $this->load($name)->down(new Schema($this->connection));
                $this->connection->delete(self::TABLE, ['migration' => $name]);
            }, $name, 'down');

            if ($onRun !== null) {
                $onRun($name);
            }
        }

        return $names;
    }

    /** @return list<array{migration: string, ran: bool, batch: int|null}> */
    public function status(): array
    {
        $ran = $this->ran();
        $status = [];

        foreach (array_unique([...$this->files(), ...array_keys($ran)]) as $name) {
            $status[] = ['migration' => $name, 'ran' => isset($ran[$name]), 'batch' => isset($ran[$name]) ? (int) $ran[$name] : null];
        }

        return $status;
    }

    private function load(string $name): Migration
    {
        $file = $this->locate()[$name] ?? null;

        if ($file === null || !is_file($file)) {
            throw new RuntimeException(
                "Migration file [$name.php] is missing from " . implode(', ', $this->paths) . '.'
            );
        }

        $migration = (static fn (string $file) => require $file)($file);

        if (!$migration instanceof Migration) {
            throw new RuntimeException("Migration [$name] must return an instance of " . Migration::class . '.');
        }

        return $migration;
    }

    private function runInTransaction(callable $callback, string $name, string $direction): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $transactional = !$platform instanceof AbstractMySQLPlatform && !$platform instanceof OraclePlatform;

        try {
            $transactional ? $this->connection->transactional($callback) : $callback();
        } catch (Throwable $e) {
            throw new RuntimeException("Migration [$name] failed ($direction): " . $e->getMessage(), 0, $e);
        }
    }

    private function ensureRepository(): void
    {
        $manager = $this->connection->createSchemaManager();

        if ($manager->tablesExist([self::TABLE])) {
            return;
        }

        $table = new Table(self::TABLE);
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('migration', 'string', ['length' => 255]);
        $table->addColumn('batch', 'integer');
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['migration']);

        $manager->createTable($table);
    }
}
