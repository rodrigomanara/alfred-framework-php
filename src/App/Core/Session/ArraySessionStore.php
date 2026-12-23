<?php

namespace Albert\App\Core\Session;

/** In-memory session store, for tests and single-process tools. */
class ArraySessionStore implements SessionStore
{
    /** @var array<string, array{data: array<string, mixed>, last_activity: int}> */
    private array $sessions = [];

    public function __construct(private readonly ?\Closure $clock = null)
    {
    }

    public function read(string $id, int $maxIdleSeconds): ?array
    {
        $row = $this->sessions[$id] ?? null;

        if ($row === null || $row['last_activity'] < $this->now() - $maxIdleSeconds) {
            return null;
        }

        return $row;
    }

    public function write(string $id, array $data, int $now): void
    {
        // Round-trip through JSON like the database store, so tests see the same semantics.
        $this->sessions[$id] = [
            'data' => json_decode(json_encode($data, JSON_THROW_ON_ERROR), true),
            'last_activity' => $now,
        ];
    }

    public function destroy(string $id): void
    {
        unset($this->sessions[$id]);
    }

    public function gc(int $maxIdleSeconds, int $now): void
    {
        foreach ($this->sessions as $id => $row) {
            if ($row['last_activity'] < $now - $maxIdleSeconds) {
                unset($this->sessions[$id]);
            }
        }
    }

    /** @return string[] stored ids (test helper) */
    public function ids(): array
    {
        return array_keys($this->sessions);
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
