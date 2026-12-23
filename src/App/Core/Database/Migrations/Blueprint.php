<?php

namespace Albert\App\Core\Database\Migrations;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Table;

/**
 * A Doctrine DBAL Table with shorthand column helpers. Every helper returns the
 * DBAL Column, so modifiers chain on it:
 *
 *     $table->text('body')->setNotnull(false);
 *     $table->boolean('published')->setDefault(false);
 *
 * Anything not covered here is plain DBAL (addColumn, addIndex, dropColumn, ...).
 */
class Blueprint extends Table
{
    /** Auto-increment integer primary key. */
    public function id(string $name = 'id'): Column
    {
        $column = $this->addColumn($name, 'integer', ['autoincrement' => true, 'unsigned' => true]);
        $this->setPrimaryKey([$name]);

        return $column;
    }

    public function string(string $name, int $length = 255): Column
    {
        return $this->addColumn($name, 'string', ['length' => $length]);
    }

    public function text(string $name): Column
    {
        return $this->addColumn($name, 'text');
    }

    public function integer(string $name): Column
    {
        return $this->addColumn($name, 'integer');
    }

    public function bigInteger(string $name): Column
    {
        return $this->addColumn($name, 'bigint');
    }

    public function boolean(string $name): Column
    {
        return $this->addColumn($name, 'boolean');
    }

    public function float(string $name): Column
    {
        return $this->addColumn($name, 'float');
    }

    public function decimal(string $name, int $precision = 10, int $scale = 2): Column
    {
        return $this->addColumn($name, 'decimal', ['precision' => $precision, 'scale' => $scale]);
    }

    public function date(string $name): Column
    {
        return $this->addColumn($name, 'date');
    }

    public function dateTime(string $name): Column
    {
        return $this->addColumn($name, 'datetime');
    }

    public function json(string $name): Column
    {
        return $this->addColumn($name, 'json');
    }

    /** Nullable created_at / updated_at, as maintained by Model::$timestamps. */
    public function timestamps(): void
    {
        $this->dateTime('created_at')->setNotnull(false);
        $this->dateTime('updated_at')->setNotnull(false);
    }

    /**
     * Integer column referencing $on.$references with a foreign key + index.
     * $onDelete: CASCADE, SET NULL, RESTRICT or NO ACTION.
     */
    public function foreignId(string $name, string $on, string $references = 'id', string $onDelete = 'CASCADE'): Column
    {
        $column = $this->addColumn($name, 'integer', ['unsigned' => true]);
        $this->addIndex([$name]);
        $this->addForeignKeyConstraint($on, [$name], [$references], ['onDelete' => $onDelete]);

        return $column;
    }
}
