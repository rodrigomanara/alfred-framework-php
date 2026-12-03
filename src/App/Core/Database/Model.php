<?php

namespace Albert\App\Core\Database;

use Albert\App\Core\Database\Relations\BelongsTo;
use Albert\App\Core\Database\Relations\BelongsToMany;
use Albert\App\Core\Database\Relations\HasMany;
use Albert\App\Core\Database\Relations\HasOne;
use Albert\App\Core\Database\Relations\Relation;
use Albert\App\Core\Support\Str;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Connection as DbalConnection;
use InvalidArgumentException;
use JsonSerializable;
use ReflectionMethod;
use ReflectionNamedType;
use RuntimeException;

/**
 * Active Record base class.
 *
 *     class Post extends Model
 *     {
 *         protected static string $table = 'posts';            // default: snake plural of the class
 *         protected static array $fillable = ['title', 'body'];
 *         protected static array $casts = ['published' => 'bool', 'meta' => 'json'];
 *         protected static bool $timestamps = true;              // created_at / updated_at
 *
 *         public function comments(): HasMany { return $this->hasMany(Comment::class); }
 *     }
 *
 *     Post::query()->where('published', true)->with('comments')->latest()->get();
 *
 * Relationship methods must be public and declare their relation return type;
 * that's how $post->comments knows to lazy-load (and nothing else is ever called
 * through property access).
 *
 * @method static QueryBuilder<static> whereIn(string $column, array $values)
 * @method static QueryBuilder<static> whereNull(string $column)
 * @method static QueryBuilder<static> whereNotNull(string $column)
 * @method static QueryBuilder<static> orderBy(string $column, string $direction = 'asc')
 * @method static QueryBuilder<static> latest(?string $column = null)
 * @method static QueryBuilder<static> limit(int $limit)
 * @method static static|null first()
 */
abstract class Model implements JsonSerializable
{
    public const CREATED_AT = 'created_at';
    public const UPDATED_AT = 'updated_at';

    private const IDENTIFIER = '[A-Za-z_][A-Za-z0-9_]*';

    protected static ?DbalConnection $connection = null;

    /** Defaults to the snake_case plural of the class name (BlogPost → blog_posts). */
    protected static string $table = '';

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
     * Columns (and relations) left out of toArray()/json_encode() (e.g. password hashes, tokens).
     *
     * @var string[]
     */
    protected static array $hidden = [];

    /**
     * Attribute casts: int, float, string, bool, json (alias array), datetime.
     * Values are converted when set (bool → 0/1, json → string, datetime → 'Y-m-d H:i:s' UTC)
     * and back when read ($post->published is a real bool, $post->created_at a DateTimeImmutable).
     *
     * @var array<string, string>
     */
    protected static array $casts = [];

    /** Maintain created_at/updated_at (UTC) on save(). */
    protected static bool $timestamps = false;

    /** @var array<class-string, array<string, bool>> */
    private static array $relationMethodCache = [];

    /** Raw (database-form) column values. */
    public array $attributes = [];

    /** Column values as last loaded from / saved to the database. */
    protected array $original = [];

    /** @var array<string, Model|list<Model>|null> loaded relations */
    protected array $relations = [];

    /** Whether this model is backed by a database row (decides INSERT vs UPDATE). */
    protected bool $persisted = false;

    public function __construct(array $attributes = [])
    {
        $this->fill($attributes);
    }

    // ---------------------------------------------------------------- connection & metadata

    public static function setConnection(DbalConnection $connection): void
    {
        self::$connection = $connection;
    }

    public static function getConnection(): DbalConnection
    {
        if (self::$connection === null) {
            throw new RuntimeException('No database connection has been set. Call Model::setConnection() first.');
        }

        return self::$connection;
    }

    /** @deprecated use getConnection() */
    protected static function connection(): DbalConnection
    {
        return static::getConnection();
    }

    public static function table(): string
    {
        return static::$table !== '' ? static::$table : Str::plural(Str::snake(Str::classBasename(static::class)));
    }

    public static function primaryKeyName(): string
    {
        return static::$primaryKey;
    }

    public function getKey(): mixed
    {
        return $this->attributes[static::$primaryKey] ?? null;
    }

    public function isPersisted(): bool
    {
        return $this->persisted;
    }

    // ---------------------------------------------------------------- querying

    /** @return QueryBuilder<static> */
    public static function query(): QueryBuilder
    {
        return new QueryBuilder(static::class);
    }

    /** @return QueryBuilder<static> */
    public static function with(string ...$relations): QueryBuilder
    {
        return static::query()->with(...$relations);
    }

    /** Forwards other static calls to a fresh query: Post::orderBy('id')->get(). */
    public static function __callStatic(string $method, array $arguments): mixed
    {
        return static::query()->$method(...$arguments);
    }

    /** @return list<static> */
    public static function all(): array
    {
        return static::query()->get();
    }

    public static function count(): int
    {
        return static::query()->count();
    }

    /**
     * One page of rows ordered by primary key, plus totals for building API pagination.
     *
     * @return array{data: list<static>, total: int, page: int, per_page: int, last_page: int}
     */
    public static function paginate(int $perPage = 15, int $page = 1): array
    {
        return static::query()->paginate($perPage, $page);
    }

    public static function find(int|string $id): ?static
    {
        /** @var static|null */
        return static::query()->find($id);
    }

    /** @throws ModelNotFoundException (a 404 HttpException) */
    public static function findOrFail(int|string $id): static
    {
        /** @var static */
        return static::query()->findOrFail($id);
    }

    /**
     * Rows where $column equals $value (null → IS NULL). For other operators or
     * chaining use query()->where(...).
     *
     * @return list<static>
     */
    public static function where(string $column, mixed $value): array
    {
        return static::query()->where($column, $value)->get();
    }

    // ---------------------------------------------------------------- persistence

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

        // Re-read so database defaults (e.g. published = false) are present.
        return static::find($model->getKey()) ?? $model;
    }

    /** Builds a model from a trusted database row, bypassing mass-assignment rules. */
    public static function newFromRow(array $row): static
    {
        $model = new static();
        $model->attributes = $row;
        $model->persisted = true;
        $model->syncOriginal();

        return $model;
    }

    /** @deprecated use newFromRow() */
    protected static function hydrate(array $row): static
    {
        return static::newFromRow($row);
    }

    /** INSERT for new models; UPDATE of the changed columns for persisted ones. */
    public function save(): void
    {
        $now = static::$timestamps ? gmdate('Y-m-d H:i:s') : null;

        if ($this->persisted) {
            $dirty = $this->getDirty();
            unset($dirty[static::$primaryKey]);

            if ($dirty === []) {
                return;
            }

            if ($now !== null) {
                $dirty[static::UPDATED_AT] = $this->attributes[static::UPDATED_AT] = $now;
            }

            static::getConnection()->update(
                static::quotedTableName(),
                static::quoteKeys($dirty),
                [static::quoteIdentifier(static::$primaryKey) => $this->getKey()]
            );
        } else {
            if ($now !== null) {
                $this->attributes[static::CREATED_AT] ??= $now;
                $this->attributes[static::UPDATED_AT] ??= $now;
            }

            static::getConnection()->insert(static::quotedTableName(), static::quoteKeys($this->attributes));

            if ($this->getKey() === null) {
                $id = static::getConnection()->lastInsertId();
                $this->attributes[static::$primaryKey] = is_numeric($id) ? (int) $id : $id;
            }

            $this->persisted = true;
        }

        $this->syncOriginal();
    }

    /** fill() + save(). */
    public function update(array $attributes): static
    {
        $this->fill($attributes)->save();

        return $this;
    }

    public function delete(): void
    {
        if ($this->getKey() === null) {
            return;
        }

        static::getConnection()->delete(
            static::quotedTableName(),
            [static::quoteIdentifier(static::$primaryKey) => $this->getKey()]
        );

        $this->persisted = false;
    }

    /** Reloads attributes from the database and drops loaded relations. */
    public function refresh(): static
    {
        $fresh = static::find($this->getKey());

        if ($fresh === null) {
            throw new ModelNotFoundException(static::class);
        }

        $this->attributes = $fresh->attributes;
        $this->relations = [];
        $this->syncOriginal();

        return $this;
    }

    /** @return array<string, mixed> columns changed since load/save (raw values) */
    public function getDirty(): array
    {
        $dirty = [];

        foreach ($this->attributes as $key => $value) {
            if (!array_key_exists($key, $this->original) || !self::sameValue($this->original[$key], $value)) {
                $dirty[$key] = $value;
            }
        }

        return $dirty;
    }

    public function isDirty(?string $attribute = null): bool
    {
        $dirty = $this->getDirty();

        return $attribute === null ? $dirty !== [] : array_key_exists($attribute, $dirty);
    }

    /** @internal marks the current attributes as matching the database */
    public function syncOriginal(): void
    {
        $this->original = $this->attributes;
    }

    // ---------------------------------------------------------------- attributes

    /** Assigns only the mass-assignable subset of $attributes; the rest is silently dropped. */
    public function fill(array $attributes): static
    {
        foreach ($attributes as $key => $value) {
            if (static::isFillable((string) $key)) {
                $this->setAttribute((string) $key, $value);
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

    /** Sets one attribute (no fillable check), converting it to its stored form per $casts. */
    public function setAttribute(string $key, mixed $value): static
    {
        $cast = static::castFor($key);
        $this->attributes[$key] = $cast !== null ? self::castIn($cast, $value) : $value;

        return $this;
    }

    /** Reads one attribute, converted per $casts. */
    public function getAttribute(string $key): mixed
    {
        $value = $this->attributes[$key] ?? null;

        $cast = static::castFor($key);

        return $cast !== null ? self::castOut($cast, $value) : $value;
    }

    public function toArray(): array
    {
        $hidden = array_flip(static::$hidden);
        $array = [];

        foreach ($this->attributes as $key => $value) {
            if (isset($hidden[$key])) {
                continue;
            }

            $value = $this->getAttribute($key);
            $array[$key] = $value instanceof DateTimeInterface ? $value->format(DateTimeInterface::ATOM) : $value;
        }

        foreach ($this->relations as $name => $related) {
            if (isset($hidden[$name])) {
                continue;
            }

            $array[$name] = match (true) {
                $related instanceof Model => $related->toArray(),
                is_array($related) => array_map(fn (Model $model) => $model->toArray(), $related),
                default => null,
            };
        }

        return $array;
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __get(string $name): mixed
    {
        if (array_key_exists($name, $this->attributes)) {
            return $this->getAttribute($name);
        }

        if (array_key_exists($name, $this->relations)) {
            return $this->relations[$name];
        }

        if (static::isRelationMethod($name)) {
            return $this->relations[$name] = $this->relation($name)->getResults();
        }

        return null;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->setAttribute($name, $value);
    }

    public function __isset(string $name): bool
    {
        if (array_key_exists($name, $this->attributes)) {
            return $this->attributes[$name] !== null;
        }

        return array_key_exists($name, $this->relations) || static::isRelationMethod($name);
    }

    // ---------------------------------------------------------------- relations

    /** Eager-load relations onto this (already fetched) model: $post->load('comments.author'). */
    public function load(string ...$relations): static
    {
        static::query()->with(...$relations)->eagerLoadOn([$this]);

        return $this;
    }

    /** @param Model|list<Model>|null $value */
    public function setRelation(string $name, Model|array|null $value): static
    {
        $this->relations[$name] = $value;

        return $this;
    }

    public function relationLoaded(string $name): bool
    {
        return array_key_exists($name, $this->relations);
    }

    /** The Relation object returned by relationship method $name. */
    public function relation(string $name): Relation
    {
        if (!static::isRelationMethod($name)) {
            throw new InvalidArgumentException(sprintf('Call to undefined relationship [%s] on [%s].', $name, static::class));
        }

        return $this->$name();
    }

    /**
     * @param class-string<Model> $related
     * @param string|null $foreignKey column on the related table (default: <this_model>_id)
     */
    protected function hasMany(string $related, ?string $foreignKey = null, ?string $localKey = null): HasMany
    {
        return new HasMany($this, $related, $foreignKey ?? self::defaultForeignKey(static::class), $localKey ?? static::$primaryKey);
    }

    /** @param class-string<Model> $related */
    protected function hasOne(string $related, ?string $foreignKey = null, ?string $localKey = null): HasOne
    {
        return new HasOne($this, $related, $foreignKey ?? self::defaultForeignKey(static::class), $localKey ?? static::$primaryKey);
    }

    /**
     * @param class-string<Model> $related
     * @param string|null $foreignKey column on this table (default: <related_model>_id)
     */
    protected function belongsTo(string $related, ?string $foreignKey = null, ?string $ownerKey = null): BelongsTo
    {
        return new BelongsTo($this, $related, $foreignKey ?? self::defaultForeignKey($related), $ownerKey ?? $related::primaryKeyName());
    }

    /**
     * @param class-string<Model> $related
     * @param string|null $pivotTable default: both singular snake names, sorted, joined by "_" (post_tag)
     */
    protected function belongsToMany(
        string $related,
        ?string $pivotTable = null,
        ?string $foreignPivotKey = null,
        ?string $relatedPivotKey = null,
    ): BelongsToMany {
        $names = [Str::snake(Str::classBasename(static::class)), Str::snake(Str::classBasename($related))];
        sort($names);

        return new BelongsToMany(
            $this,
            $related,
            $pivotTable ?? implode('_', $names),
            $foreignPivotKey ?? self::defaultForeignKey(static::class),
            $relatedPivotKey ?? self::defaultForeignKey($related),
            static::$primaryKey,
            $related::primaryKeyName(),
        );
    }

    /** True only for public, parameterless instance methods declaring a Relation return type. */
    protected static function isRelationMethod(string $name): bool
    {
        if (isset(self::$relationMethodCache[static::class][$name])) {
            return self::$relationMethodCache[static::class][$name];
        }

        $isRelation = false;

        if (method_exists(static::class, $name)) {
            $method = new ReflectionMethod(static::class, $name);
            $type = $method->getReturnType();
            $isRelation = $method->isPublic()
                && !$method->isStatic()
                && $method->getNumberOfRequiredParameters() === 0
                && $type instanceof ReflectionNamedType
                && is_a($type->getName(), Relation::class, true);
        }

        return self::$relationMethodCache[static::class][$name] = $isRelation;
    }

    /** @param class-string $class */
    private static function defaultForeignKey(string $class): string
    {
        return Str::snake(Str::classBasename($class)) . '_id';
    }

    // ---------------------------------------------------------------- casting

    /** The cast for $key: from $casts, or datetime for the timestamp columns. */
    protected static function castFor(string $key): ?string
    {
        if (isset(static::$casts[$key])) {
            return static::$casts[$key];
        }

        return static::$timestamps && ($key === static::CREATED_AT || $key === static::UPDATED_AT) ? 'datetime' : null;
    }

    private static function castIn(string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'int', 'integer' => (int) $value,
            'float', 'double' => (float) $value,
            'string' => (string) $value,
            'bool', 'boolean' => (int) (bool) $value,
            'json', 'array' => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'datetime' => self::toDateTime($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            default => throw new InvalidArgumentException(sprintf('Unknown cast [%s].', $type)),
        };
    }

    private static function castOut(string $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'int', 'integer' => (int) $value,
            'float', 'double' => (float) $value,
            'string' => (string) $value,
            'bool', 'boolean' => (bool) $value,
            'json', 'array' => is_string($value) ? json_decode($value, true, 512, JSON_THROW_ON_ERROR) : $value,
            'datetime' => new DateTimeImmutable((string) $value, new DateTimeZone('UTC')),
            default => throw new InvalidArgumentException(sprintf('Unknown cast [%s].', $type)),
        };
    }

    private static function toDateTime(mixed $value): DateTimeImmutable
    {
        return match (true) {
            $value instanceof DateTimeInterface => DateTimeImmutable::createFromInterface($value),
            is_int($value) => (new DateTimeImmutable('@' . $value)),
            default => new DateTimeImmutable((string) $value, new DateTimeZone('UTC')),
        };
    }

    private static function sameValue(mixed $a, mixed $b): bool
    {
        if ($a === $b) {
            return true;
        }

        // The driver may hand back "1" where the app set 1 (or 1.0): not a real change.
        return is_scalar($a) && is_scalar($b) && !is_bool($a) && !is_bool($b) && (string) $a === (string) $b;
    }

    // ---------------------------------------------------------------- identifier quoting

    /**
     * Identifiers can't be bound as parameters, so they're validated against a strict
     * whitelist ([schema.][table.]column) and then quoted. This stops SQL injection through
     * column names, e.g. where($request->query->get('field'), ...) or attacker-chosen
     * array keys in create().
     *
     * @internal used by QueryBuilder, relations and migrations
     */
    public static function quoteIdentifier(string $identifier): string
    {
        if (!preg_match('/^' . self::IDENTIFIER . '(\.' . self::IDENTIFIER . '){0,2}$/D', $identifier)) {
            throw new InvalidArgumentException(sprintf('Invalid column name [%s].', $identifier));
        }

        return static::getConnection()->quoteIdentifier($identifier);
    }

    /** @internal */
    public static function quotedTableName(): string
    {
        $table = static::table();

        if (!preg_match('/^' . self::IDENTIFIER . '(\.' . self::IDENTIFIER . ')?$/D', $table)) {
            throw new InvalidArgumentException(sprintf('Invalid table name [%s].', $table));
        }

        return static::getConnection()->quoteIdentifier($table);
    }

    /** @deprecated use quoteIdentifier() */
    protected static function quoteColumn(string $identifier): string
    {
        return static::quoteIdentifier($identifier);
    }

    /** @deprecated use quotedTableName() */
    protected static function quotedTable(): string
    {
        return static::quotedTableName();
    }

    protected static function quoteKeys(array $data): array
    {
        $quoted = [];
        foreach ($data as $column => $value) {
            $quoted[static::quoteIdentifier((string) $column)] = $value;
        }

        return $quoted;
    }
}
