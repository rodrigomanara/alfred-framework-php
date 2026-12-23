<?php

namespace Albert\App\Core\Auth;

use InvalidArgumentException;

/**
 * Password hashing (PHP's password_* API: bcrypt by default, Argon2id when
 * PASSWORD_HASH_ALGO=argon2id and PHP was built with it). Hashes are salted and
 * self-describing, so changing the algorithm/cost later just rehashes on next login.
 */
final class Hasher
{
    /** bcrypt only looks at the first 72 bytes; longer input is rejected rather than silently truncated. */
    public const MAX_BYTES = 72;

    private static ?string $dummyHash = null;

    public static function make(string $password): string
    {
        if (strlen($password) > self::MAX_BYTES && self::algorithm() === PASSWORD_BCRYPT) {
            throw new InvalidArgumentException('Password is longer than ' . self::MAX_BYTES . ' bytes.');
        }

        return password_hash($password, self::algorithm(), self::options());
    }

    public static function check(string $password, string $hash): bool
    {
        return $hash !== '' && password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm(), self::options());
    }

    /** Whether $value already is a password_hash() hash (vs. a plain-text password). */
    public static function isHashed(string $value): bool
    {
        return password_get_info($value)['algo'] !== null;
    }

    /**
     * Burns the same time as a real check(), for unknown users: without it, "no
     * such account" answers measurably faster than "wrong password", which
     * leaks which emails are registered.
     */
    public static function burn(string $password): void
    {
        self::$dummyHash ??= self::make(bin2hex(random_bytes(16)));
        password_verify($password, self::$dummyHash);
    }

    private static function algorithm(): string
    {
        return getenv('PASSWORD_HASH_ALGO') === 'argon2id' && defined('PASSWORD_ARGON2ID')
            ? PASSWORD_ARGON2ID
            : PASSWORD_BCRYPT;
    }

    /** @return array<string, int> */
    private static function options(): array
    {
        if (self::algorithm() === PASSWORD_BCRYPT) {
            return ['cost' => max(10, (int) (getenv('BCRYPT_ROUNDS') ?: 12))];
        }

        return [];
    }
}
