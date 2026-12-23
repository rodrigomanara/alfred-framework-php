<?php

namespace Albert\App\Core\Database\Relations;

use Albert\App\Core\Database\Model;
use Albert\App\Core\Database\QueryBuilder;

/** Inverse of HasOne/HasMany, key on this row: a comment belongs to a post (comments.post_id → posts.id). */
class BelongsTo extends Relation
{
    /** @param class-string<Model> $related */
    public function __construct(
        Model $child,
        string $related,
        protected string $foreignKey,
        protected string $ownerKey,
    ) {
        parent::__construct($child, $related);
    }

    public function getResults(): ?Model
    {
        return $this->scopedQuery()->first();
    }

    public function eagerLoad(array $models, string $name, array $nested): void
    {
        $results = (clone $this->query)
            ->with(...$nested)
            ->whereIn($this->ownerKey, static::keys($models, $this->foreignKey))
            ->get();

        $byKey = [];
        foreach ($results as $result) {
            $byKey[(string) $result->attributes[$this->ownerKey]] = $result;
        }

        foreach ($models as $model) {
            $key = $model->attributes[$this->foreignKey] ?? null;
            $model->setRelation($name, $key === null ? null : ($byKey[(string) $key] ?? null));
        }
    }

    /** Points this child at $owner (sets the foreign key; call save() to persist). */
    public function associate(?Model $owner): Model
    {
        $this->parent->setAttribute($this->foreignKey, $owner?->attributes[$this->ownerKey] ?? null);

        return $this->parent;
    }

    protected function scopedQuery(): QueryBuilder
    {
        $key = $this->parent->attributes[$this->foreignKey] ?? null;

        return $key === null
            ? (clone $this->query)->whereIn($this->ownerKey, [])
            : (clone $this->query)->where($this->ownerKey, $key);
    }
}
