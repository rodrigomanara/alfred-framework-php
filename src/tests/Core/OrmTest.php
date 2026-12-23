<?php

namespace Albert\Tests\Core;

use Albert\App\Core\Database\Model;
use Albert\App\Core\Database\ModelNotFoundException;
use Albert\App\Core\Database\Relations\BelongsTo;
use Albert\App\Core\Database\Relations\BelongsToMany;
use Albert\App\Core\Database\Relations\HasMany;
use Albert\App\Core\Database\Relations\HasOne;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware as LoggingMiddleware;
use Doctrine\DBAL\Configuration;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

class OrmAuthor extends Model
{
    protected static string $table = 'authors';
    protected static array $fillable = ['name'];

    public function articles(): HasMany
    {
        return $this->hasMany(OrmArticle::class, 'author_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(OrmProfile::class, 'author_id');
    }

    /** Not a relation: must never be invoked through property access. */
    public function dangerous(): string
    {
        throw new \LogicException('called through __get');
    }
}

class OrmProfile extends Model
{
    protected static string $table = 'profiles';
    protected static array $fillable = ['bio'];
}

class OrmArticle extends Model
{
    protected static string $table = 'articles';
    protected static array $fillable = ['title', 'published', 'meta', 'published_at', 'views'];
    protected static array $casts = ['published' => 'bool', 'meta' => 'json', 'published_at' => 'datetime', 'views' => 'int'];
    protected static array $hidden = ['secret'];
    protected static bool $timestamps = true;

    public function author(): BelongsTo
    {
        return $this->belongsTo(OrmAuthor::class, 'author_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(OrmTag::class, 'article_tag', 'article_id', 'tag_id');
    }

    public function publishedTags(): BelongsToMany
    {
        return $this->tags()->where('tags.name', '!=', 'draft');
    }
}

class OrmTag extends Model
{
    protected static string $table = 'tags';
    protected static array $fillable = ['name'];
}

class OrmBlogCategory extends Model
{
}

class OrmBox extends Model
{
}

class QueryCounter extends AbstractLogger
{
    public int $queries = 0;

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        if (isset($context['sql'])) {
            $this->queries++;
        }
    }
}

class OrmTest extends TestCase
{
    private Connection $db;

    private QueryCounter $counter;

    protected function setUp(): void
    {
        $this->counter = new QueryCounter();
        $config = (new Configuration())->setMiddlewares([new LoggingMiddleware($this->counter)]);
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);

        foreach ([
            'CREATE TABLE authors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)',
            'CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, bio TEXT)',
            'CREATE TABLE articles (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER, title TEXT,
                published INTEGER DEFAULT 0, meta TEXT, published_at TEXT, views INTEGER DEFAULT 0, secret TEXT,
                created_at TEXT, updated_at TEXT)',
            'CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)',
            'CREATE TABLE article_tag (article_id INTEGER, tag_id INTEGER)',
        ] as $sql) {
            $this->db->executeStatement($sql);
        }

        Model::setConnection($this->db);
    }

    private function seed(): void
    {
        foreach (['ann', 'bob', 'cy'] as $name) {
            $author = OrmAuthor::create(['name' => $name]);
            $author->profile()->create(['bio' => "$name bio"]);
            foreach ([1, 2] as $i) {
                $author->articles()->create(['title' => "$name $i", 'views' => $i * 10, 'published' => $i === 1]);
            }
        }
    }

    public function test_query_builder_filters_sorts_and_limits(): void
    {
        $this->seed();

        $titles = fn (array $models) => array_map(fn (Model $m) => $m->title, $models);

        $this->assertSame(['cy 2', 'bob 2', 'ann 2'], $titles(OrmArticle::query()->where('views', '>', 10)->latest()->get()));
        $this->assertSame(['ann 1', 'ann 2'], $titles(OrmArticle::query()->where('title', 'like', 'ann%')->orderBy('id')->get()));
        $this->assertSame(3, OrmArticle::query()->where('published', true)->count());
        $this->assertSame(['bob 1'], $titles(OrmArticle::query()->whereIn('title', ['bob 1', 'nope'])->get()));
        $this->assertSame([], OrmArticle::query()->whereIn('title', [])->get());
        $this->assertSame(['ann 1', 'cy 1'], $titles(
            OrmArticle::query()
                ->where('published', true)
                ->where(fn ($q) => $q->where('title', 'ann 1')->orWhere('title', 'cy 1'))
                ->orderBy('id')
                ->get()
        ));
        $this->assertSame(['ann 2'], $titles(OrmArticle::query()->orderBy('id')->offset(1)->limit(1)->get()));
        $this->assertSame([10, 20], array_map('intval', OrmArticle::query()->where('title', 'like', 'bob%')->orderBy('id')->pluck('views')));
        $this->assertTrue(OrmArticle::query()->where('title', 'cy 2')->exists());
        $this->assertSame('cy 2', OrmArticle::orderBy('id', 'desc')->first()->title);
    }

    public function test_bulk_update_and_delete(): void
    {
        $this->seed();

        $this->assertSame(3, OrmArticle::query()->where('views', 20)->update(['views' => 99]));
        $this->assertSame(3, OrmArticle::query()->where('views', 99)->count());
        $this->assertSame(3, OrmArticle::query()->where('views', 99)->delete());
        $this->assertSame(3, OrmArticle::count());
    }

    public function test_where_null_handling(): void
    {
        OrmArticle::create(['title' => 'no meta']);
        OrmArticle::create(['title' => 'meta', 'meta' => ['a' => 1]]);

        $this->assertSame('no meta', OrmArticle::where('meta', null)[0]->title);
        $this->assertSame('meta', OrmArticle::query()->whereNotNull('meta')->first()->title);
    }

    public function test_paginate_with_constraints(): void
    {
        $this->seed();

        $page = OrmArticle::query()->where('published', false)->paginate(2, 2);

        $this->assertSame(3, $page['total']);
        $this->assertSame(2, $page['last_page']);
        $this->assertCount(1, $page['data']);
        $this->assertSame('cy 2', $page['data'][0]->title);
    }

    public function test_lazy_relations(): void
    {
        $this->seed();
        $ann = OrmAuthor::find(1);

        $this->assertSame(['ann 1', 'ann 2'], array_map(fn ($a) => $a->title, $ann->articles));
        $this->assertSame('ann bio', $ann->profile->bio);
        $this->assertSame('ann', OrmArticle::find(1)->author->name);
        $this->assertSame(1, $ann->articles()->where('views', 20)->count());
        $this->assertSame('ann 2', $ann->articles()->where('views', 20)->first()->title);
        $this->assertNull((new OrmArticle())->author);
        $this->assertSame([], (new OrmAuthor())->articles);
    }

    public function test_property_access_only_invokes_declared_relations(): void
    {
        $author = OrmAuthor::create(['name' => 'x']);

        $this->assertNull($author->dangerous);
        $this->assertNull($author->delete);
        $this->assertNotNull(OrmAuthor::find($author->id), 'delete() ran through property access');
    }

    public function test_eager_loading_avoids_n_plus_one(): void
    {
        $this->seed();
        foreach (OrmArticle::all() as $article) {
            $article->tags()->attach([OrmTag::create(['name' => 't' . $article->id])->id]);
        }

        $this->counter->queries = 0;
        $authors = OrmAuthor::with('articles.tags', 'profile')->get();
        $this->assertSame(4, $this->counter->queries, '1 authors + 1 articles + 1 tags + 1 profiles');

        $this->counter->queries = 0;
        foreach ($authors as $author) {
            $this->assertCount(2, $author->articles);
            $this->assertSame($author->name . ' bio', $author->profile->bio);
            foreach ($author->articles as $article) {
                $this->assertSame(['t' . $article->id], array_map(fn ($t) => $t->name, $article->tags));
                $this->assertArrayNotHasKey('pivot_parent_key__', $article->tags[0]->attributes);
            }
        }
        $this->assertSame(0, $this->counter->queries, 'relations were lazy-loaded after with()');

        $articles = OrmArticle::with('author')->get();
        $this->assertSame('bob', $articles[2]->author->name);

        $json = json_decode((string) json_encode($authors[0]), true);
        $this->assertSame('ann 1', $json['articles'][0]['title']);
        $this->assertSame('t1', $json['articles'][0]['tags'][0]['name']);
    }

    public function test_load_on_existing_model(): void
    {
        $this->seed();
        $author = OrmAuthor::find(2)->load('articles');

        $this->assertTrue($author->relationLoaded('articles'));
        $this->assertCount(2, $author->articles);
    }

    public function test_many_to_many_attach_detach_sync(): void
    {
        $article = OrmArticle::create(['title' => 'a']);
        [$php, $sql, $draft] = [OrmTag::create(['name' => 'php']), OrmTag::create(['name' => 'sql']), OrmTag::create(['name' => 'draft'])];

        $article->tags()->attach([$php, $sql->id]);
        $this->assertSame(['php', 'sql'], array_map(fn ($t) => $t->name, $article->tags()->orderBy('tags.name')->get()));

        $result = $article->tags()->sync([$sql->id, $draft->id]);
        $this->assertSame([$draft->id], $result['attached']);
        $this->assertSame([$php->id], array_map('intval', $result['detached']));
        $this->assertSame(['draft', 'sql'], array_map(fn ($t) => $t->name, $article->tags()->orderBy('tags.name')->get()));

        // Constraints in the relation definition apply to lazy and eager loading.
        $this->assertSame(['sql'], array_map(fn ($t) => $t->name, $article->publishedTags));
        $eager = OrmArticle::with('publishedTags')->get()[0];
        $this->assertSame(['sql'], array_map(fn ($t) => $t->name, $eager->publishedTags));

        $this->assertSame(2, $article->tags()->detach());
        $this->assertSame([], $article->tags()->get());
    }

    public function test_belongs_to_associate(): void
    {
        $author = OrmAuthor::create(['name' => 'z']);
        $article = OrmArticle::create(['title' => 'orphan']);

        $article->author()->associate($author);
        $article->save();

        $this->assertSame('z', OrmArticle::find($article->id)->author->name);
    }

    public function test_casts_round_trip(): void
    {
        $when = new DateTimeImmutable('2026-03-04 05:06:07', new \DateTimeZone('Europe/Lisbon'));
        $article = OrmArticle::create([
            'title' => 'cast',
            'published' => true,
            'meta' => ['tags' => ['x'], 'n' => 1],
            'published_at' => $when,
            'views' => '42',
        ]);

        $fresh = OrmArticle::find($article->id);
        $this->assertTrue($fresh->published);
        $this->assertSame(['tags' => ['x'], 'n' => 1], $fresh->meta);
        $this->assertSame(42, $fresh->views);
        $this->assertInstanceOf(DateTimeImmutable::class, $fresh->published_at);
        $this->assertSame($when->getTimestamp(), $fresh->published_at->getTimestamp());
        $this->assertSame('2026-03-04T05:06:07+00:00', $fresh->toArray()['published_at']);
        $this->assertSame(1, $this->db->fetchOne('SELECT published FROM articles WHERE id = ?', [$article->id]));
    }

    public function test_timestamps_and_dirty_tracking(): void
    {
        $article = OrmArticle::create(['title' => 'ts']);
        $this->assertInstanceOf(DateTimeImmutable::class, $article->created_at);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/', $article->toArray()['created_at']);
        $this->assertNotNull($article->updated_at);
        $this->assertFalse($article->isDirty());

        $this->db->executeStatement("UPDATE articles SET updated_at = '2000-01-01 00:00:00'");
        $article->refresh();

        $article->save(); // nothing changed: no write
        $this->assertSame('2000-01-01 00:00:00', $this->db->fetchOne('SELECT updated_at FROM articles'));

        $article->title = 'changed';
        $this->assertTrue($article->isDirty('title'));
        $this->assertSame(['title' => 'changed'], $article->getDirty());
        $article->save();

        $this->assertNotSame('2000-01-01 00:00:00', $this->db->fetchOne('SELECT updated_at FROM articles'));
        $this->assertFalse($article->isDirty());
    }

    public function test_update_only_writes_changed_columns(): void
    {
        $article = OrmArticle::create(['title' => 'a', 'views' => 1]);
        // Another process changes views in the meantime...
        $this->db->executeStatement('UPDATE articles SET views = 50');

        $article->update(['title' => 'b']);

        // ...and our save doesn't clobber it with a stale value.
        $this->assertSame(50, (int) $this->db->fetchOne('SELECT views FROM articles'));
        $this->assertSame('b', $this->db->fetchOne('SELECT title FROM articles'));
    }

    public function test_hidden_columns_are_not_serialised(): void
    {
        $this->db->insert('articles', ['title' => 't', 'secret' => 's3cret']);

        $this->assertStringNotContainsString('s3cret', (string) json_encode(OrmArticle::all()));
    }

    public function test_find_or_fail_is_a_404(): void
    {
        try {
            OrmArticle::findOrFail(123);
            $this->fail('expected ModelNotFoundException');
        } catch (ModelNotFoundException $e) {
            $this->assertSame(404, $e->getStatusCode());
            $this->assertSame('OrmArticle not found.', $e->getMessage());
        }
    }

    public function test_default_table_name(): void
    {
        $this->assertSame('orm_blog_categories', OrmBlogCategory::table());
        $this->assertSame('orm_boxes', OrmBox::table());
    }
}
