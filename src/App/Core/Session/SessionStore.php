<?php

namespace Albert\App\Core\Session;

/**
 * Server-side session storage. Payloads are plain arrays (stored as JSON, never
 * unserialize()d), so a tampered store row can't instantiate objects.
 */
interface SessionStore
{
    /**
     * @return array{data: array<string, mixed>, last_activity: int}|null null when the
     *         session doesn't exist (or is older than $maxIdleSeconds)
     */
    public function read(string $id, int $maxIdleSeconds): ?array;

    /** @param array<string, mixed> $data */
    public function write(string $id, array $data, int $now): void;

    public function destroy(string $id): void;

    /** Deletes sessions idle for longer than $maxIdleSeconds. */
    public function gc(int $maxIdleSeconds, int $now): void;
}
