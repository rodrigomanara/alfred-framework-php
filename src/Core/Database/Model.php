<?php

namespace Albert\Core\Database;

use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Exception;
use InvalidArgumentException;
use JsonSerializable;
use RuntimeException;

abstract class Model implements JsonSerializable
{
    protected static ?DbalConnection $connection = null;

    protected static string $table;

    protected static string $primaryKey = 'id';

    /**
     * Columns that create()/fill()/new Model([...]) may set. Secure by default:
     * nothing is mass-assignable until a model lists its columns here.
     *
     * @var string[]
     */
    protected static array $fillable = [];

    /**
     * Columns that may never be mass-assigned, even if listed in $fillable.
     * ['*'] (the default) blocks everything not explicitly $fillable.
     *
     * @var string[]
     */
    protected static array $guarded = ['*'];

    /**
     * Columns left out of toArray()/json_encode() (e.g. password hashes, tokens).
     *
     * @var string[]
     */
    protected static array $hidden = [];

    public array $attributes = [];

    public function __construct(array $attributes = [])
    {
        $this->fill($attributes);
    }

    public static function setConnection(DbalConnection $connection): void
    {
        static::$connection = $connection;
    }

    protected static function connection(): DbalConnection
    {
        if (static::$connection === null) {
            throw new RuntimeException('No database connection has been set. Call Model::setConnection() first.');
        }

        return static::$connection;
    }

    /** Assigns only the mass-assignable subset of $attributes; the rest is silently dropped. */
    public function fill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            if (static::isFillable((string) $key)) {
                $this->attributes[$key] = $value;
            }
        }

        return $this;
    }

    public static function isFillable(string $column): bool
    {
        if (in_array($column, static::$guarded, true)) {
            return false;
        }

        if (in_array($column, static::$fillable, true)) {
            return true;
        }

        return !in_array('*', static::$guarded, true);
    }

    /** Builds a model from a trusted database row, bypassing mass-assignment rules. */
    protected static function hydrate(array $row): static
    {
        $model = new static();
        $model->attributes = $row;

        return $model;
    }

    /** @return static[]
     * @throws Exception
     */
    public static function all(): array
    {
        $rows = static::connection()->fetchAllAssociative('SELECT * FROM ' . static::quotedTable());

        return array_map(fn (array $row) => static::hydrate($row), $rows);
    }

    public static function find(int|string $id): ?static
    {
        $row = static::connection()->fetchAssociative(
            'SELECT * FROM ' . static::quotedTable() . ' WHERE ' . static::quoteColumn(static::$primaryKey) . ' = ?',
            [$id]
        );

        return $row === false ? null : static::hydrate($row);
    }

    /** @return static[] */
    public static function where(string $column, mixed $value): array
    {
        $rows = static::connection()->fetchAllAssociative(
            'SELECT * FROM ' . static::quotedTable() . ' WHERE ' . static::quoteColumn($column) . ' = ?',
            [$value]
        );

        return array_map(fn (array $row) => static::hydrate($row), $rows);
    }

    public static function create(array $attributes): static
    {
        $model = new static($attributes);

        if ($attributes !== [] && $model->attributes === []) {
            throw new RuntimeException(sprintf(
                'None of the given attributes are mass-assignable on %s. '
                . 'Declare them in protected static array $fillable.',
                static::class
            ));
        }

        $model->save();

        return static::find($model->attributes[static::$primaryKey]) ?? $model;
    }

    public function save(): void
    {
        $primaryKey = static::$primaryKey;

        if (isset($this->attributes[$primaryKey])) {
            $id = $this->attributes[$primaryKey];
            $data = $this->attributes;
            unset($data[$primaryKey]);
            static::connection()->update(
                static::quotedTable(),
                static::quoteKeys($data),
                [static::quoteColumn($primaryKey) => $id]
            );

            return;
        }

        static::connection()->insert(static::quotedTable(), static::quoteKeys($this->attributes));
        $this->attributes[$primaryKey] = (int) static::connection()->lastInsertId();
    }

    public function delete(): void
    {
        static::connection()->delete(
            static::quotedTable(),
            [static::quoteColumn(static::$primaryKey) => $this->attributes[static::$primaryKey]]
        );
    }

    public function toArray(): array
    {
        return array_diff_key($this->attributes, array_flip(static::$hidden));
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __get(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->attributes[$name]);
    }

    /**
     * Identifiers can't be bound as parameters, so they're validated against a strict
     * whitelist and then quoted. This stops SQL injection through column names, e.g.
     * where($request->query->get('field'), ...) or attacker-chosen array keys in create().
     */
    protected static function quoteColumn(string $identifier): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier)) {
            throw new InvalidArgumentException(sprintf('Invalid column name [%s].', $identifier));
        }

        return static::connection()->quoteIdentifier($identifier);
    }

    protected static function quotedTable(): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D', static::$table)) {
            throw new InvalidArgumentException(sprintf('Invalid table name [%s].', static::$table));
        }

        return static::connection()->quoteIdentifier(static::$table);
    }

    protected static function quoteKeys(array $data): array
    {
        $quoted = [];
        foreach ($data as $column => $value) {
            $quoted[static::quoteColumn((string) $column)] = $value;
        }

        return $quoted;
    }
}
