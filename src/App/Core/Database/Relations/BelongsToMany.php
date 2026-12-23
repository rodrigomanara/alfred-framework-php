<?php

namespace Albert\App\Core\Database\Relations;

use Albert\App\Core\Database\Model;
use Albert\App\Core\Database\QueryBuilder;

/**
 * Many-to-many through a pivot table: posts ⟷ tags via post_tag(post_id, tag_id).
 * attach()/detach()/sync() manage the pivot rows.
 */
class BelongsToMany extends Relation
{
    /** Alias for the parent key selected from the pivot; stripped from the related models. */
    private const PIVOT_KEY = 'pivot_parent_key__';

    /** @param class-string<Model> $related */
    public function __construct(
        Model $parent,
        string $related,
        protected string $pivotTable,
        protected string $foreignPivotKey,
        protected string $relatedPivotKey,
        protected string $parentKey,
        protected string $relatedKey,
    ) {
        parent::__construct($parent, $related);

        $relatedTable = $related::table();
        $this->query
            ->select($relatedTable . '.*', $this->pivotColumn($this->foreignPivotKey) . ' as ' . self::PIVOT_KEY)
            ->join(
                $this->pivotTable,
                $this->pivotColumn($this->relatedPivotKey),
                '=',
                $relatedTable . '.' . $this->relatedKey
            );
    }

    /** @return list<Model> */
    public function get(): array
    {
        return array_map(fn (Model $model) => $this->stripPivotKey($model), parent::get());
    }

    /** @return list<Model> */
    public function getResults(): array
    {
        return $this->get();
    }

    public function eagerLoad(array $models, string $name, array $nested): void
    {
        $results = (clone $this->query)
            ->with(...$nested)
            ->whereIn($this->pivotColumn($this->foreignPivotKey), static::keys($models, $this->parentKey))
            ->get();

        $grouped = [];
        foreach ($results as $result) {
            $parentKey = (string) $result->attributes[self::PIVOT_KEY];
            $grouped[$parentKey][] = $this->stripPivotKey($result);
        }

        foreach ($models as $model) {
            $key = $model->attributes[$this->parentKey] ?? null;
            $model->setRelation($name, $key === null ? [] : ($grouped[(string) $key] ?? []));
        }
    }

    /**
     * Inserts pivot rows linking this parent to $ids (keys or models).
     *
     * @param int|string|Model|array<int|string|Model> $ids
     * @param array<string, mixed> $extra extra pivot columns, e.g. ['role' => 'editor']
     */
    public function attach(int|string|Model|array $ids, array $extra = []): void
    {
        $connection = Model::getConnection();
        $table = Model::quoteIdentifier($this->pivotTable);

        foreach ($this->normalizeIds($ids) as $id) {
            $row = [$this->foreignPivotKey => $this->parentKeyValue(), $this->relatedPivotKey => $id] + $extra;
            $quoted = [];
            foreach ($row as $column => $value) {
                $quoted[Model::quoteIdentifier((string) $column)] = $value;
            }
            $connection->insert($table, $quoted);
        }
    }

    /**
     * Deletes pivot rows for $ids, or every pivot row of this parent when null.
     *
     * @param int|string|Model|array<int|string|Model>|null $ids
     * @return int rows removed
     */
    public function detach(int|string|Model|array|null $ids = null): int
    {
        $sql = sprintf(
            'DELETE FROM %s WHERE %s = ?',
            Model::quoteIdentifier($this->pivotTable),
            Model::quoteIdentifier($this->foreignPivotKey)
        );
        $bindings = [$this->parentKeyValue()];

        if ($ids !== null) {
            $ids = $this->normalizeIds($ids);
            if ($ids === []) {
                return 0;
            }
            $sql .= sprintf(
                ' AND %s IN (%s)',
                Model::quoteIdentifier($this->relatedPivotKey),
                implode(', ', array_fill(0, count($ids), '?'))
            );
            array_push($bindings, ...$ids);
        }

        return (int) Model::getConnection()->executeStatement($sql, $bindings);
    }

    /**
     * Makes the pivot hold exactly $ids for this parent.
     *
     * @param array<int|string|Model> $ids
     * @return array{attached: list<int|string>, detached: list<int|string>}
     */
    public function sync(array $ids): array
    {
        $wanted = $this->normalizeIds($ids);
        $current = Model::getConnection()->fetchFirstColumn(
            sprintf(
                'SELECT %s FROM %s WHERE %s = ?',
                Model::quoteIdentifier($this->relatedPivotKey),
                Model::quoteIdentifier($this->pivotTable),
                Model::quoteIdentifier($this->foreignPivotKey)
            ),
            [$this->parentKeyValue()]
        );

        $currentKeys = array_map('strval', $current);
        $wantedKeys = array_map('strval', $wanted);
        $detach = array_values(array_filter($current, fn ($id) => !in_array((string) $id, $wantedKeys, true)));
        $attach = array_values(array_filter($wanted, fn ($id) => !in_array((string) $id, $currentKeys, true)));

        $this->detach($detach);
        if ($attach !== []) {
            $this->attach($attach);
        }

        return ['attached' => $attach, 'detached' => $detach];
    }

    protected function scopedQuery(): QueryBuilder
    {
        $key = $this->parent->attributes[$this->parentKey] ?? null;
        $column = $this->pivotColumn($this->foreignPivotKey);

        return $key === null
            ? (clone $this->query)->whereIn($column, [])
            : (clone $this->query)->where($column, $key);
    }

    protected function processResults(mixed $result): mixed
    {
        if ($result instanceof Model) {
            return $this->stripPivotKey($result);
        }

        if (is_array($result) && isset($result['data']) && is_array($result['data'])) {
            $result['data'] = $this->processResults($result['data']);

            return $result;
        }

        if (is_array($result) && array_is_list($result)) {
            return array_map(fn ($item) => $item instanceof Model ? $this->stripPivotKey($item) : $item, $result);
        }

        return $result;
    }

    private function pivotColumn(string $column): string
    {
        return $this->pivotTable . '.' . $column;
    }

    private function parentKeyValue(): mixed
    {
        return $this->parent->attributes[$this->parentKey]
            ?? throw new \LogicException('Save the parent model before changing its many-to-many relations.');
    }

    private function stripPivotKey(Model $model): Model
    {
        unset($model->attributes[self::PIVOT_KEY]);
        $model->syncOriginal();

        return $model;
    }

    /**
     * @param int|string|Model|array<int|string|Model> $ids
     * @return list<int|string>
     */
    private function normalizeIds(int|string|Model|array $ids): array
    {
        $ids = is_array($ids) ? $ids : [$ids];

        return array_values(array_map(
            fn ($id) => $id instanceof Model ? $id->attributes[$this->relatedKey] : $id,
            $ids
        ));
    }
}
