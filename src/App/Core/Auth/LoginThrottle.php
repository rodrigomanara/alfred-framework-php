<?php

namespace Albert\App\Core\Auth;

use Albert\App\Core\Security\BruteForce\DatabaseStateStore;
use BrutalForce\Cache\StateStoreInterface;

/**
 * Counts failed logins per (email, client IP) and per client IP, and locks
 * further attempts once either budget is spent. Complements the global
 * BruteForceMiddleware, which only looks at request cadence: a slow, patient
 * password-guesser never trips that one, but does trip this.
 *
 * State lives in the same server-side store as the brute-force guard
 * (DatabaseStateStore), so clearing cookies doesn't reset it.
 *
 *     if ($seconds = $throttle->lockedFor($email, $ip)) { ...429 / form error... }
 *     $auth->attempt(...) ? $throttle->clear($email, $ip) : $throttle->hit($email, $ip);
 */
class LoginThrottle
{
    public function __construct(
        private readonly StateStoreInterface $store,
        private readonly int $maxPerAccount = 5,
        private readonly int $maxPerIp = 50,
        private readonly int $decaySeconds = 900,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** Seconds until another attempt is allowed (0 = allowed now). */
    public function lockedFor(string $email, string $ip): int
    {
        return max(
            $this->remaining($this->accountKey($email, $ip), $this->maxPerAccount),
            $this->remaining($this->ipKey($ip), $this->maxPerIp),
        );
    }

    /** Records a failed attempt. */
    public function hit(string $email, string $ip): void
    {
        $this->increment($this->accountKey($email, $ip));
        $this->increment($this->ipKey($ip));
        $this->flush();
    }

    /** Successful login: reset the account counter (the IP counter decays on its own). */
    public function clear(string $email, string $ip): void
    {
        $key = $this->accountKey($email, $ip);
        $this->store->remove($key, 'attempts');
        $this->store->remove($key, 'reset_at');
        $this->flush();
    }

    private function remaining(string $key, int $max): int
    {
        $resetAt = (int) $this->store->get($key, 'reset_at');

        if ($resetAt <= $this->now()) {
            return 0;
        }

        return (int) $this->store->get($key, 'attempts') >= $max ? $resetAt - $this->now() : 0;
    }

    private function increment(string $key): void
    {
        $resetAt = (int) $this->store->get($key, 'reset_at');

        if ($resetAt <= $this->now()) {
            $this->store->set($key, 'attempts', 1);
            $this->store->set($key, 'reset_at', $this->now() + $this->decaySeconds);

            return;
        }

        $this->store->set($key, 'attempts', (int) $this->store->get($key, 'attempts') + 1);
    }

    private function accountKey(string $email, string $ip): string
    {
        return 'login|' . hash('sha256', AuthManager::normaliseEmail($email) . '|' . $ip);
    }

    private function ipKey(string $ip): string
    {
        return 'login-ip|' . $ip;
    }

    private function flush(): void
    {
        if ($this->store instanceof DatabaseStateStore) {
            $this->store->flush();
        }
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
