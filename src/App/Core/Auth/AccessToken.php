<?php

namespace Albert\App\Core\Auth;

use Albert\App\Core\Database\Model;
use DateTimeImmutable;

/**
 * A personal access token (API bearer token), table `personal_access_tokens`.
 *
 * Only the SHA-256 of the token is stored: the plain-text value is shown once,
 * when it's created (TokenRepository::create()), and can't be recovered from
 * the database.
 *
 * @property int $id
 * @property int $user_id
 * @property string $name
 * @property string $token
 * @property array<int, string>|null $abilities
 * @property DateTimeImmutable|null $last_used_at
 * @property DateTimeImmutable|null $expires_at
 */
class AccessToken extends Model
{
    protected static string $table = 'personal_access_tokens';

    protected static array $fillable = ['user_id', 'name', 'token', 'abilities', 'expires_at'];

    protected static array $hidden = ['token'];

    protected static array $casts = [
        'user_id' => 'int',
        'abilities' => 'json',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected static bool $timestamps = true;

    /** Abilities are scopes such as "tasks:read"; "*" grants all of them. */
    public function can(string $ability): bool
    {
        $abilities = is_array($this->abilities) ? $this->abilities : [];

        return in_array('*', $abilities, true) || in_array($ability, $abilities, true);
    }

    public function isExpired(?DateTimeImmutable $now = null): bool
    {
        $expires = $this->expires_at;

        return $expires instanceof DateTimeImmutable && $expires <= ($now ?? new DateTimeImmutable('now'));
    }
}
