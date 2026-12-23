<?php

namespace Albert\App\Core\Database\Relations;

use Albert\App\Core\Database\Model;

/** One-to-one, key on the related row: a user has one profile (profiles.user_id → users.id). */
class HasOne extends HasOneOrMany
{
    public function getResults(): ?Model
    {
        return $this->scopedQuery()->first();
    }

    public function eagerLoad(array $models, string $name, array $nested): void
    {
        $grouped = $this->loadGrouped($models, $nested);

        foreach ($models as $model) {
            $key = $model->attributes[$this->localKey] ?? null;
            $model->setRelation($name, $key === null ? null : ($grouped[(string) $key][0] ?? null));
        }
    }
}
