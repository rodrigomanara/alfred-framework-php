<?php

namespace Albert\App\Core\Database\Relations;

use Albert\App\Core\Database\Model;

/** One-to-many: a post has many comments (comments.post_id → posts.id). */
class HasMany extends HasOneOrMany
{
    /** @return list<Model> */
    public function getResults(): array
    {
        return $this->get();
    }

    public function eagerLoad(array $models, string $name, array $nested): void
    {
        $grouped = $this->loadGrouped($models, $nested);

        foreach ($models as $model) {
            $key = $model->attributes[$this->localKey] ?? null;
            $model->setRelation($name, $key === null ? [] : ($grouped[(string) $key] ?? []));
        }
    }
}
