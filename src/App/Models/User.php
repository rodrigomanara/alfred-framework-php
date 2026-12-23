<?php

namespace Albert\App\Models;

use Albert\App\Core\Auth\Hasher;
use Albert\App\Core\Database\Model;
use Albert\App\Core\Database\Relations\HasMany;

/**
 * Application user (session login on the web, bearer tokens on the API).
 *
 * `password` is hashed whenever it's set with a plain-text value, so
 * User::create(['password' => 'secret…']) can never store it in clear, and it's
 * $hidden, so the hash never reaches JSON/GraphQL output. `is_admin` isn't
 * fillable: a sign-up form can't make itself an admin.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property bool $is_admin
 */
class User extends Model
{
    protected static string $table = 'users';

    protected static array $fillable = ['name', 'email', 'password'];

    protected static array $hidden = ['password'];

    protected static array $casts = ['is_admin' => 'bool'];

    protected static bool $timestamps = true;

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function setAttribute(string $key, mixed $value): static
    {
        if ($key === 'password' && is_string($value) && !Hasher::isHashed($value)) {
            $value = Hasher::make($value);
        } elseif ($key === 'email' && is_string($value)) {
            $value = strtolower(trim($value));
        }

        return parent::setAttribute($key, $value);
    }
}
