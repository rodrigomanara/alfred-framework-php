<?php

namespace Albert\App\Core\Database;

use Closure;
use InvalidArgumentException;

/**
 * Fluent SELECT/UPDATE/DELETE builder for one Model class:
 *
 *     Post::query()->where('published', true)->where('views', '>', 10)
 *         ->orderBy('id', 'desc')->limit(10)->with('comments.author')->get();
 *
 * Values are always bound as parameters. Identifiers (columns, tables) can't be
 * bound, so every one goes through Model::quoteIdentifier(), which rejects
 * anything that isn't a plain [schema.]table.column name. Operators and sort
 * directions are whitelisted.
 *
 * @template TModel of Model
 */
class QueryBuilder
{
    private const OPERATORS = ['=', '!=', '<>', '<', '<=', '>', '>=', 'like', 'not like'];

    /** @var list<array{boolean: string, sql: string, bindings: list<mixed>}> */
    private array $wheres = [];

    /** @var list<string> quoted "col ASC" fragments */
    private array $orders = [];

    /** @var list<string> quoted select expressions */
    private array $columns = [];

    /** @var list<string> quoted JOIN clauses */
    private array $joins = [];

    private ?int $limit = null;

    private ?int $offset = null;

    /** @var array<string, list<string>> relation name => nested relation paths */
    private array $eager = [];

    /** @param class-string<TModel> $model */
    public function __construct(private readonly string $model)
    {
    }

    /** @return class-string<TModel> */
    public function getModel(): string
    {
        return $this->model;
    }

    /**
     * where('col', $value), where('col', '>=', $value), or a closure for a
     * parenthesised group: where(fn (QueryBuilder $q) => $q->where(...)->orWhere(...)).
     * A null value with = / != becomes IS NULL / IS NOT NULL.
     */
    public function where(string|Closure $column, mixed $operator = null, mixed $value = null): static
    {
        if (!$column instanceof Closure && func_num_args() === 2) {
            [$operator, $value] = ['=', $operator];
        }

        return $this->addWhere('AND', $column, $operator, $value);
    }

    public function orWhere(string|Closure $column, mixed $operator = null, mixed $value = null): static
    {
        if (!$column instanceof Closure && func_num_args() === 2) {
            [$operator, $value] = ['=', $operator];
        }

        return $this->addWhere('OR', $column, $operator, $value);
    }

    /** @param array<mixed> $values an empty list matches nothing */
    public function whereIn(string $column, array $values): static
    {
        if ($values === []) {
            return $this->pushWhere('AND', '1 = 0', []);
        }

        $values = array_values($values);
        $placeholders = implode(', ', array_fill(0, count($values), '?'));

        return $this->pushWhere('AND', Model::quoteIdentifier($column) . " IN ($placeholders)", $values);
    }

    /** @param array<mixed> $values an empty list matches everything */
    public function whereNotIn(string $column, array $values): static
    {
        if ($values === []) {
            return $this;
        }

        $values = array_values($values);
        $placeholders = implode(', ', array_fill(0, count($values), '?'));

        return $this->pushWhere('AND', Model::quoteIdentifier($column) . " NOT IN ($placeholders)", $values);
    }

    public function whereNull(string $column): static
    {
        return $this->pushWhere('AND', Model::quoteIdentifier($column) . ' IS NULL', []);
    }

    public function whereNotNull(string $column): static
    {
        return $this->pushWhere('AND', Model::quoteIdentifier($column) . ' IS NOT NULL', []);
    }

    public function orderBy(string $column, string $direction = 'asc'): static
    {
        $direction = strtoupper($direction);

        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            throw new InvalidArgumentException(sprintf('Invalid sort direction [%s].', $direction));
        }

        $this->orders[] = Model::quoteIdentifier($column) . ' ' . $direction;

        return $this;
    }

    /** Newest first, by $column (defaults to the primary key). */
    public function latest(?string $column = null): static
    {
        return $this->orderBy($column ?? $this->model::primaryKeyName(), 'desc');
    }

    public function limit(int $limit): static
    {
        $this->limit = max(0, $limit);

        return $this;
    }

    public function offset(int $offset): static
    {
        $this->offset = max(0, $offset);

        return $this;
    }

    public function forPage(int $page, int $perPage): static
    {
        return $this->offset((max(1, $page) - 1) * max(1, $perPage))->limit(max(1, $perPage));
    }

    /**
     * Columns to select: "col", "table.col", "table.*" or "table.col as alias".
     * Defaults to "<table>.*".
     */
    public function select(string ...$columns): static
    {
        foreach ($columns as $column) {
            if (preg_match('/^(.+?)\s+as\s+(.+)$/iD', trim($column), $m)) {
                $this->columns[] = Model::quoteIdentifier($m[1]) . ' AS ' . Model::quoteIdentifier($m[2]);
            } elseif (str_ends_with($column, '.*')) {
                $this->columns[] = Model::quoteIdentifier(substr($column, 0, -2)) . '.*';
            } else {
                $this->columns[] = Model::quoteIdentifier($column);
            }
        }

        return $this;
    }

    /** INNER JOIN $table ON $first $operator $second (all identifiers). */
    public function join(string $table, string $first, string $operator, string $second): static
    {
        if (!in_array($operator, ['=', '!=', '<>', '<', '<=', '>', '>='], true)) {
            throw new InvalidArgumentException(sprintf('Invalid join operator [%s].', $operator));
        }

        $this->joins[] = sprintf(
            'INNER JOIN %s ON %s %s %s',
            Model::quoteIdentifier($table),
            Model::quoteIdentifier($first),
            $operator,
            Model::quoteIdentifier($second)
        );

        return $this;
    }

    /**
     * Eager-load relationships (one extra query per relation, not per row):
     * with('comments'), with('comments.author', 'tags').
     */
    public function with(string ...$relations): static
    {
        foreach ($relations as $path) {
            $segments = explode('.', $path, 2);
            $this->eager[$segments[0]] ??= [];

            if (isset($segments[1])) {
                $this->eager[$segments[0]][] = $segments[1];
            }
        }

        return $this;
    }

    /** @return list<TModel> */
    public function get(): array
    {
        [$sql, $bindings] = $this->toSql();
        $rows = $this->model::getConnection()->fetchAllAssociative($sql, $bindings);
        $models = array_map(fn (array $row) => $this->model::newFromRow($row), $rows);

        $this->eagerLoadOn($models);

        return $models;
    }

    /** @return TModel|null */
    public function first(): ?Model
    {
        return (clone $this)->limit(1)->get()[0] ?? null;
    }

    /** @return TModel|null */
    public function find(int|string $id): ?Model
    {
        return (clone $this)->where($this->qualify($this->model::primaryKeyName()), $id)->first();
    }

    /** @return TModel */
    public function findOrFail(int|string $id): Model
    {
        return $this->find($id) ?? throw new ModelNotFoundException($this->model);
    }

    /** @return TModel */
    public function firstOrFail(): Model
    {
        return $this->first() ?? throw new ModelNotFoundException($this->model);
    }

    public function count(): int
    {
        [$where, $bindings] = $this->compileWheres();
        $sql = 'SELECT COUNT(*) FROM ' . $this->model::quotedTableName() . $this->compileJoins() . $where;

        return (int) $this->model::getConnection()->fetchOne($sql, $bindings);
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    /** @return list<mixed> one column's values */
    public function pluck(string $column): array
    {
        $query = clone $this;
        $query->columns = [];
        $query->eager = [];
        [$sql, $bindings] = $query->select($column)->toSql();

        return $this->model::getConnection()->fetchFirstColumn($sql, $bindings);
    }

    /**
     * One page of models (ordered by primary key unless orderBy() was called) plus totals.
     *
     * @return array{data: list<TModel>, total: int, page: int, per_page: int, last_page: int}
     */
    public function paginate(int $perPage = 15, int $page = 1): array
    {
        $perPage = max(1, $perPage);
        $page = max(1, $page);
        $total = $this->count();

        $query = (clone $this)->forPage($page, $perPage);
        if ($query->orders === []) {
            $query->orderBy($this->qualify($this->model::primaryKeyName()));
        }

        return [
            'data' => $query->get(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /**
     * Bulk UPDATE of every matching row. Raw values: no fillable check, casts or
     * timestamps (load the models and save() them if you need those).
     *
     * @param array<string, mixed> $values
     */
    public function update(array $values): int
    {
        if ($values === []) {
            return 0;
        }

        $sets = [];
        foreach (array_keys($values) as $column) {
            $sets[] = Model::quoteIdentifier((string) $column) . ' = ?';
        }

        [$where, $bindings] = $this->compileWheres();
        $sql = 'UPDATE ' . $this->model::quotedTableName() . ' SET ' . implode(', ', $sets) . $where;

        return (int) $this->model::getConnection()->executeStatement(
            $sql,
            [...array_values($values), ...$bindings]
        );
    }

    /** Bulk DELETE of every matching row. */
    public function delete(): int
    {
        [$where, $bindings] = $this->compileWheres();
        $sql = 'DELETE FROM ' . $this->model::quotedTableName() . $where;

        return (int) $this->model::getConnection()->executeStatement($sql, $bindings);
    }

    /** @return array{0: string, 1: list<mixed>} */
    public function toSql(): array
    {
        $columns = $this->columns === [] ? [$this->model::quotedTableName() . '.*'] : $this->columns;
        [$where, $bindings] = $this->compileWheres();

        $sql = 'SELECT ' . implode(', ', $columns) . ' FROM ' . $this->model::quotedTableName()
            . $this->compileJoins() . $where;

        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }

        if ($this->limit !== null || $this->offset !== null) {
            $sql = $this->model::getConnection()->getDatabasePlatform()
                ->modifyLimitQuery($sql, $this->limit, $this->offset ?? 0);
        }

        return [$sql, $bindings];
    }

    /**
     * Loads this builder's with() relations onto already-fetched models.
     *
     * @param list<Model> $models
     */
    public function eagerLoadOn(array $models): void
    {
        if ($models === []) {
            return;
        }

        foreach ($this->eager as $name => $nested) {
            $models[0]->relation($name)->eagerLoad($models, $name, $nested);
        }
    }

    /** "id" → "posts.id", so it stays unambiguous when the query has joins. */
    private function qualify(string $column): string
    {
        return $this->joins === [] || str_contains($column, '.') ? $column : $this->model::table() . '.' . $column;
    }

    private function addWhere(string $boolean, string|Closure $column, mixed $operator, mixed $value): static
    {
        if ($column instanceof Closure) {
            $nested = new self($this->model);
            $column($nested);
            [$sql, $bindings] = $nested->compileWhereList();

            return $sql === '' ? $this : $this->pushWhere($boolean, "($sql)", $bindings);
        }

        $operator = strtolower(trim((string) $operator));

        if (!in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException(sprintf('Invalid where operator [%s].', $operator));
        }

        $quoted = Model::quoteIdentifier($column);

        if ($value === null && in_array($operator, ['=', '!=', '<>'], true)) {
            return $this->pushWhere($boolean, $quoted . ($operator === '=' ? ' IS NULL' : ' IS NOT NULL'), []);
        }

        if (is_bool($value)) {
            $value = (int) $value;
        }

        return $this->pushWhere($boolean, sprintf('%s %s ?', $quoted, strtoupper($operator)), [$value]);
    }

    /** @param list<mixed> $bindings */
    private function pushWhere(string $boolean, string $sql, array $bindings): static
    {
        $this->wheres[] = ['boolean' => $boolean, 'sql' => $sql, 'bindings' => $bindings];

        return $this;
    }

    /** @return array{0: string, 1: list<mixed>} " WHERE ..." (or "") and its bindings */
    private function compileWheres(): array
    {
        [$sql, $bindings] = $this->compileWhereList();

        return [$sql === '' ? '' : ' WHERE ' . $sql, $bindings];
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function compileWhereList(): array
    {
        $sql = '';
        $bindings = [];

        foreach ($this->wheres as $i => $where) {
            $sql .= ($i === 0 ? '' : ' ' . $where['boolean'] . ' ') . $where['sql'];
            array_push($bindings, ...$where['bindings']);
        }

        return [$sql, $bindings];
    }

    private function compileJoins(): string
    {
        return $this->joins === [] ? '' : ' ' . implode(' ', $this->joins);
    }
}
