<?php

namespace Albert\App\Core\Session;

use RuntimeException;

/**
 * Loads/saves sessions and tracks the one belonging to the request in flight
 * (set by StartSession for the duration of the request, null otherwise — e.g.
 * on API routes, which are stateless).
 */
class SessionManager
{
    /** Untouched sessions get their last_activity refreshed at most this often. */
    private const TOUCH_INTERVAL = 60;

    private ?Session $current = null;

    /** @var array<string, int> session id => last_activity as loaded */
    private array $loadedAt = [];

    public function __construct(
        private readonly SessionStore $store,
        private readonly SessionConfig $config = new SessionConfig(),
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function config(): SessionConfig
    {
        return $this->config;
    }

    public function store(): SessionStore
    {
        return $this->store;
    }

    /**
     * The session for a cookie value. Unknown, expired or malformed ids get a
     * brand-new id ("strict mode"): a client can never choose its own session id.
     */
    public function load(mixed $id): Session
    {
        if (Session::isValidId($id)) {
            $row = $this->store->read($id, $this->config->lifetimeSeconds());

            if ($row !== null) {
                $this->loadedAt[$id] = $row['last_activity'];

                return new Session($id, $row['data'], true);
            }
        }

        return new Session(Session::generateId());
    }

    /**
     * Persists the session if anything changed (or it's due a last_activity
     * touch), deleting ids it moved away from. Empty, never-stored sessions
     * aren't written at all, so anonymous visitors cost no database writes.
     */
    public function save(Session $session): void
    {
        $now = $this->now();

        foreach ($session->obsoleteIds() as $old) {
            $this->store->destroy($old);
            unset($this->loadedAt[$old]);
        }

        $stored = isset($this->loadedAt[$session->id()]);

        if ($session->isEmpty()) {
            if ($stored) {
                $this->store->destroy($session->id());
                unset($this->loadedAt[$session->id()]);
            }
            $session->markSaved();

            return;
        }

        $due = !$stored || $this->loadedAt[$session->id()] < $now - self::TOUCH_INTERVAL;

        if ($session->isDirty() || $due) {
            $this->store->write($session->id(), $session->payload(), $now);
            $this->loadedAt[$session->id()] = $now;
        }

        $session->markSaved();

        [$chance, $outOf] = $this->config->lottery;
        if ($chance > 0 && random_int(1, $outOf) <= $chance) {
            $this->store->gc($this->config->lifetimeSeconds(), $now);
        }
    }

    /** Whether the session row exists in the store (after save()). */
    public function isStored(Session $session): bool
    {
        return isset($this->loadedAt[$session->id()]);
    }

    public function setCurrent(?Session $session): void
    {
        $this->current = $session;
    }

    public function current(): ?Session
    {
        return $this->current;
    }

    /** The current session, or an exception explaining the route lacks StartSession. */
    public function require(): Session
    {
        return $this->current ?? throw new RuntimeException(
            'No session for this request: add StartSession to the route (the "web" middleware group).'
        );
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
