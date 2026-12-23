<?php

namespace Albert\App\Core\Session;

use InvalidArgumentException;

/**
 * Session cookie/lifetime settings (SESSION_* env vars, see .env.example).
 *
 * The cookie is always HttpOnly and SameSite (Lax by default), carries no
 * Expires (it dies with the browser session; the server enforces the idle
 * timeout), and is Secure whenever the request is HTTPS. On HTTPS its name gets
 * the "__Host-" prefix, so browsers refuse it unless it is Secure, host-only and
 * Path=/ — a sibling subdomain can't plant a session cookie for this host.
 */
final class SessionConfig
{
    public function __construct(
        public readonly string $cookie = 'albert_session',
        public readonly int $lifetimeMinutes = 120,
        public readonly ?bool $secure = null,
        public readonly string $sameSite = 'lax',
        /** [chance, out of]: probability per request of purging expired sessions */
        public readonly array $lottery = [2, 100],
    ) {
        if (!preg_match('/^[A-Za-z0-9_]+$/D', $cookie)) {
            throw new InvalidArgumentException("Invalid session cookie name [$cookie].");
        }
        if (!in_array($sameSite, ['lax', 'strict'], true)) {
            // "none" would send the cookie on cross-site POSTs, defeating a layer of CSRF defence.
            throw new InvalidArgumentException('SESSION_SAME_SITE must be lax or strict.');
        }
        if ($lifetimeMinutes < 1) {
            throw new InvalidArgumentException('SESSION_LIFETIME must be at least 1 minute.');
        }
    }

    public static function fromEnv(): self
    {
        $secure = getenv('SESSION_SECURE_COOKIE');

        return new self(
            cookie: getenv('SESSION_COOKIE') ?: 'albert_session',
            lifetimeMinutes: (int) (getenv('SESSION_LIFETIME') ?: 120),
            secure: $secure === false || $secure === '' || $secure === 'auto' ? null : $secure === 'true',
            sameSite: strtolower(getenv('SESSION_SAME_SITE') ?: 'lax'),
        );
    }

    public function lifetimeSeconds(): int
    {
        return $this->lifetimeMinutes * 60;
    }

    public function isSecure(bool $requestIsSecure): bool
    {
        return $this->secure ?? $requestIsSecure;
    }

    public function cookieName(bool $requestIsSecure): string
    {
        return $this->isSecure($requestIsSecure) ? '__Host-' . $this->cookie : $this->cookie;
    }
}
