<?php

namespace Albert\App\Models;

use Albert\App\Core\Database\Model;

/**
 * Example model behind the demo REST + GraphQL APIs. Its table comes from the
 * migration App/migrations/2026_01_01_000000_create_posts_table.php (`bin/console migrate`).
 *
 * @property int $id
 * @property string $title
 * @property string|null $body
 * @property bool $published
 */
class Post extends Model
{
    protected static string $table = 'posts';

    protected static array $fillable = ['title', 'body', 'published'];

    /** Stored as 0/1 (binds the same on SQLite, MySQL and Postgres), read back as a real bool. */
    protected static array $casts = ['published' => 'bool'];
}
