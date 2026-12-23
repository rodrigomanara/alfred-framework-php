<?php

namespace Albert\App\Core\Database\Relations;

use Albert\App\Core\Database\Model;
use Albert\App\Core\Database\QueryBuilder;

/** The parent's key is stored on the related rows ($related->$foreignKey = $parent->$localKey). */
abstract class HasOneOrMany extends Relation
{
    /** @param class-string<Model> $related */
    public function __construct(
        Model $parent,
        string $related,
        protected string $foreignKey,
        protected string $localKey,
    ) {
        parent::__construct($parent, $related);
    }

    /** Creates a related model with the foreign key set to this parent. */
    public function create(array $attributes = []): Model
    {
        $model = new $this->related($attributes);

        return $this->save($model);
    }

    /** Sets the foreign key on $model to this parent and saves it. */
    public function save(Model $model): Model
    {
        $model->setAttribute($this->foreignKey, $this->parentKey());
        $model->save();

        return $model;
    }

    protected function scopedQuery(): QueryBuilder
    {
        $key = $this->parentKey();

        return $key === null
            ? (clone $this->query)->whereIn($this->foreignKey, [])
            : (clone $this->query)->where($this->foreignKey, $key);
    }

    protected function parentKey(): mixed
    {
        return $this->parent->attributes[$this->localKey] ?? null;
    }

    /**
     * @param list<Model> $models
     * @param list<string> $nested
     * @return array<string, list<Model>> related models grouped by foreign key
     */
    protected function loadGrouped(array $models, array $nested): array
    {
        $results = (clone $this->query)
            ->with(...$nested)
            ->whereIn($this->foreignKey, static::keys($models, $this->localKey))
            ->get();

        $grouped = [];
        foreach ($results as $result) {
            $grouped[(string) $result->attributes[$this->foreignKey]][] = $result;
        }

        return $grouped;
    }
}
