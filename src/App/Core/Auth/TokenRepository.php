<?php

namespace Albert\App\Core\Auth;

use Albert\App\Core\Database\Model;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Issues, finds and revokes personal access tokens.
 *
 *     $new = $tokens->create($user, 'cli', ['tasks:read']);
 *     echo $new->plainText;   // "alb_…" — show it once; only its hash is stored
 */
class TokenRepository
{
    public const PREFIX = 'alb_';

    /** last_used_at is refreshed at most this often (avoids a write per API call). */
    private const TOUCH_INTERVAL = 60;

    /**
     * @param string[] $abilities
     * @return array{token: AccessToken, plainText: string}
     */
    public function create(
        Model $user,
        string $name,
        array $abilities = ['*'],
        ?DateTimeInterface $expiresAt = null
    ): array {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw new InvalidArgumentException('Token name must be 1-100 characters.');
        }
        foreach ($abilities as $ability) {
            if (!is_string($ability) || !preg_match('/^(\*|[a-z0-9_-]+(:[a-z0-9_-]+)*)$/D', $ability)) {
                throw new InvalidArgumentException('Invalid token ability.');
            }
        }

        $plainText = self::PREFIX . bin2hex(random_bytes(32));

        $token = new AccessToken();
        $token->setAttribute('user_id', $user->getKey());
        $token->setAttribute('name', $name);
        $token->setAttribute('token', self::hash($plainText));
        $token->setAttribute('abilities', array_values(array_unique($abilities)));
        $token->setAttribute('expires_at', $expiresAt);
        $token->save();

        return ['token' => $token, 'plainText' => $plainText];
    }

    /** The valid (existing, unexpired) token for a bearer value, else null. */
    public function find(string $plainText): ?AccessToken
    {
        if (!str_starts_with($plainText, self::PREFIX) || strlen($plainText) !== strlen(self::PREFIX) + 64) {
            return null;
        }

        /** @var AccessToken|null $token */
        $token = AccessToken::query()->where('token', self::hash($plainText))->first();

        if ($token === null || $token->isExpired()) {
            return null;
        }

        $lastUsed = $token->last_used_at;
        $now = new DateTimeImmutable('now');
        if (!$lastUsed instanceof DateTimeImmutable || $lastUsed->getTimestamp() < $now->getTimestamp() - self::TOUCH_INTERVAL) {
            $token->setAttribute('last_used_at', $now);
            $token->save();
        }

        return $token;
    }

    /** @return list<AccessToken> */
    public function forUser(Model $user): array
    {
        /** @var list<AccessToken> */
        return AccessToken::query()->where('user_id', $user->getKey())->orderBy('id', 'desc')->get();
    }

    /** Deletes one of $user's tokens; false if it isn't theirs / doesn't exist. */
    public function revoke(Model $user, int $tokenId): bool
    {
        return AccessToken::query()
            ->where('id', $tokenId)
            ->where('user_id', $user->getKey())
            ->delete() > 0;
    }

    public function revokeAll(Model $user): int
    {
        return AccessToken::query()->where('user_id', $user->getKey())->delete();
    }

    /**
     * SHA-256 is enough here (unlike passwords): tokens are 256 random bits, so
     * there's nothing to brute-force, and a fast hash keeps lookups indexable.
     */
    public static function hash(string $plainText): string
    {
        return hash('sha256', $plainText);
    }
}
