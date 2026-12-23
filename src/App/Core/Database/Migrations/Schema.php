<?php

namespace Albert\App\Core\Database\Migrations;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\AbstractSchemaManager;

/** Schema operations handed to Migration::up()/down(), on top of DBAL's schema manager. */
class Schema
{
    /** @var AbstractSchemaManager<\Doctrine\DBAL\Platforms\AbstractPlatform> */
    private AbstractSchemaManager $manager;

    public function __construct(private readonly Connection $connection)
    {
        $this->manager = $connection->createSchemaManager();
    }

    /** @param Closure(Blueprint): void $definition */
    public function create(string $table, Closure $definition): void
    {
        $blueprint = new Blueprint($table);
        $definition($blueprint);

        $this->manager->createTable($blueprint);
    }

    /**
     * Alters an existing table: the closure gets the current definition to change
     * (addColumn, dropColumn, modifyColumn, addIndex, ...), and the difference is applied.
     *
     * @param Closure(Blueprint): void $definition
     */
    public function table(string $table, Closure $definition): void
    {
        // Introspected twice: the comparator needs two independent object graphs.
        $from = $this->manager->introspectTable($table);
        $current = $this->manager->introspectTable($table);

        $to = new Blueprint(
            $table,
            $current->getColumns(),
            $current->getIndexes(),
            $current->getUniqueConstraints(),
            $current->getForeignKeys(),
            $current->getOptions()
        );
        $definition($to);

        $diff = $this->manager->createComparator()->compareTables($from, $to);

        if (!$diff->isEmpty()) {
            $this->manager->alterTable($diff);
        }
    }

    public function drop(string $table): void
    {
        $this->manager->dropTable($table);
    }

    public function dropIfExists(string $table): void
    {
        if ($this->hasTable($table)) {
            $this->manager->dropTable($table);
        }
    }

    public function rename(string $from, string $to): void
    {
        $this->manager->renameTable($from, $to);
    }

    public function hasTable(string $table): bool
    {
        return $this->manager->tablesExist([$table]);
    }

    public function hasColumn(string $table, string $column): bool
    {
        foreach ($this->manager->listTableColumns($table) as $existing) {
            if (strcasecmp($existing->getName(), $column) === 0) {
                return true;
            }
        }

        return false;
    }

    /** Raw access for anything else (data migrations, raw SQL). */
    public function connection(): Connection
    {
        return $this->connection;
    }
}
