<?php

namespace Albert\App\Core\Database\Relations;

use Albert\App\Core\Database\Model;
use Albert\App\Core\Database\QueryBuilder;

/**
 * Base for relationships. A relation wraps a QueryBuilder for the related model:
 *
 *     $post->comments;                                  // lazy: loaded once, then cached on $post
 *     $post->comments()->where('approved', true)->get(); // constrained query
 *     Post::query()->with('comments')->get();           // eager: one query for all posts
 *
 * Builder calls are forwarded. Chainable ones (where, orderBy, ...) are remembered
 * on the relation, so a definition like `return $this->hasMany(...)->where(...)`
 * applies to lazy and eager loading alike; terminal ones (get, first, count, ...)
 * run against this parent's rows only.
 *
 * @mixin QueryBuilder<Model>
 */
abstract class Relation
{
    /** Builder with the definition's constraints, but not yet scoped to a parent. */
    protected QueryBuilder $query;

    /** @param class-string<Model> $related */
    public function __construct(protected Model $parent, protected string $related)
    {
        $this->query = $related::query();
    }

    /** The lazy-loaded value: a Model, null, or a list of Models. */
    abstract public function getResults(): mixed;

    /**
     * Loads this relation for many parents with one query and sets it on each.
     *
     * @param list<Model> $models
     * @param list<string> $nested relation paths to eager-load on the related models
     */
    abstract public function eagerLoad(array $models, string $name, array $nested): void;

    /** The definition's query, scoped to this parent. */
    abstract protected function scopedQuery(): QueryBuilder;

    /** @return list<Model> */
    public function get(): array
    {
        return $this->scopedQuery()->get();
    }

    public function __call(string $method, array $arguments): mixed
    {
        $scoped = $this->scopedQuery();
        $result = $scoped->$method(...$arguments);

        if ($result === $scoped) {
            $this->query->$method(...$arguments);

            return $this;
        }

        return $this->processResults($result);
    }

    /** Hook to post-process results of forwarded terminal calls (first, paginate, ...). */
    protected function processResults(mixed $result): mixed
    {
        return $result;
    }

    /**
     * @param list<Model> $models
     * @return list<int|string>
     */
    protected static function keys(array $models, string $attribute): array
    {
        $keys = [];
        foreach ($models as $model) {
            $value = $model->attributes[$attribute] ?? null;
            if ($value !== null) {
                $keys[(string) $value] = $value;
            }
        }

        return array_values($keys);
    }
}
