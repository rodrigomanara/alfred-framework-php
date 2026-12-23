<?php

namespace Albert\App\Core\Auth;

use Albert\App\Core\Database\Model;
use Albert\App\Core\Session\Session;
use Albert\App\Core\Session\SessionManager;
use InvalidArgumentException;

/**
 * Who is making this request.
 *
 * Two guards, one per kind of route:
 *  - session (web routes, behind StartSession): attempt()/login()/logout();
 *    the user id lives in the server-side session.
 *  - bearer token (API routes, behind AuthenticateWithToken): the middleware
 *    calls actingAs($user, $token) for the request.
 *
 * The user model is configurable (App\Models\User by default) and must have
 * `email` and `password` columns.
 */
class AuthManager
{
    public const SESSION_KEY = 'auth.user_id';

    /** Session key for the URL a guest was sent to /login from. */
    public const INTENDED_KEY = 'auth.intended';

    private ?Model $user = null;

    private ?AccessToken $token = null;

    /** The session $user was resolved from, so a new request/session re-resolves. */
    private ?Session $resolvedFor = null;

    private bool $actingViaToken = false;

    /** @param class-string<Model> $userModel */
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly string $userModel,
    ) {
        if (!is_subclass_of($userModel, Model::class)) {
            throw new InvalidArgumentException("User model [$userModel] must extend " . Model::class . '.');
        }
    }

    /** @return class-string<Model> */
    public function userModel(): string
    {
        return $this->userModel;
    }

    public function user(): ?Model
    {
        if ($this->actingViaToken) {
            return $this->user;
        }

        $session = $this->sessions->current();
        if ($session === null) {
            return null;
        }

        if ($this->resolvedFor !== $session) {
            $this->resolvedFor = $session;
            $id = $session->get(self::SESSION_KEY);
            $this->user = is_int($id) || (is_string($id) && ctype_digit($id)) ? $this->userModel::find($id) : null;

            if ($this->user === null && $id !== null) {
                // The account was deleted: drop the stale login.
                $session->forget(self::SESSION_KEY);
            }
        }

        return $this->user;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function guest(): bool
    {
        return !$this->check();
    }

    public function id(): int|string|null
    {
        return $this->user()?->getKey();
    }

    /** The access token the request authenticated with (token guard only). */
    public function token(): ?AccessToken
    {
        return $this->actingViaToken ? $this->token : null;
    }

    /**
     * Whether the current credentials allow $ability: always true for session
     * logins, the token's own abilities for bearer tokens.
     */
    public function tokenCan(string $ability): bool
    {
        if (!$this->check()) {
            return false;
        }

        return !$this->actingViaToken || ($this->token?->can($ability) ?? false);
    }

    /**
     * The user matching these credentials, or null. Takes about the same time
     * whether or not the email exists (see Hasher::burn()).
     */
    public function validate(string $email, string $password): ?Model
    {
        $user = $this->findByEmail($email);
        $hash = $user === null ? null : $user->getAttribute('password');

        if (!is_string($hash) || $hash === '') {
            Hasher::burn($password);

            return null;
        }

        if (!Hasher::check($password, $hash)) {
            return null;
        }

        if (Hasher::needsRehash($hash)) {
            $user->setAttribute('password', Hasher::make($password));
            $user->save();
        }

        return $user;
    }

    /** validate() + login(). */
    public function attempt(string $email, string $password): bool
    {
        $user = $this->validate($email, $password);

        if ($user === null) {
            return false;
        }

        $this->login($user);

        return true;
    }

    /**
     * Logs $user into the current session. Regenerates the session id and the
     * CSRF token (session fixation defence: an id/token known before login is useless after).
     */
    public function login(Model $user): void
    {
        $session = $this->sessions->require();
        $session->regenerate();
        $session->regenerateToken();
        $session->put(self::SESSION_KEY, $user->getKey());

        $this->user = $user;
        $this->resolvedFor = $session;
    }

    /** Ends the session login: all session data is dropped and the id rotated. */
    public function logout(): void
    {
        $session = $this->sessions->current();
        $session?->invalidate();

        $this->user = null;
        $this->resolvedFor = $session;
    }

    /** Authenticates the current request with an API token (stateless; nothing is stored). */
    public function actingAs(?Model $user, ?AccessToken $token = null): void
    {
        $this->actingViaToken = $user !== null;
        $this->user = $user;
        $this->token = $token;
        $this->resolvedFor = null;
    }

    /** Forgets any per-request state (the middleware call this when a request ends). */
    public function reset(): void
    {
        $this->user = null;
        $this->token = null;
        $this->resolvedFor = null;
        $this->actingViaToken = false;
    }

    public function findByEmail(string $email): ?Model
    {
        $email = self::normaliseEmail($email);

        if ($email === '' || strlen($email) > 254) {
            return null;
        }

        return $this->userModel::query()->where('email', $email)->first();
    }

    public static function normaliseEmail(string $email): string
    {
        return strtolower(trim($email));
    }
}
