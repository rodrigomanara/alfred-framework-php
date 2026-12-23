<?php

namespace Albert\App\Models;

use Albert\App\Core\Database\Model;
use Albert\App\Core\Database\Relations\BelongsTo;

/**
 * Example app: a task owned by a user. Ownership checks live in App\Policies\TaskPolicy.
 * `user_id` isn't fillable — controllers set it from the authenticated user, so
 * a request body can't assign a task to someone else.
 *
 * @property int $id
 * @property int $user_id
 * @property string $title
 * @property string|null $notes
 * @property bool $done
 * @property string|null $due_on
 */
class Task extends Model
{
    protected static string $table = 'tasks';

    protected static array $fillable = ['title', 'notes', 'done', 'due_on'];

    protected static array $casts = ['user_id' => 'int', 'done' => 'bool'];

    protected static bool $timestamps = true;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
