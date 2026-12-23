<?php

namespace Albert\App\Core\Session;

/**
 * One request's view of a server-side session. Loaded and saved by the
 * StartSession middleware; controllers get it from $request->session() or the
 * SessionManager.
 *
 * Values must be JSON-serialisable (scalars/arrays): store ids, not models.
 *
 * Flash data lives for exactly the next request: flash() during request N makes
 * the value readable (getFlash()) during request N+1, then it's gone.
 */
final class Session
{
    public const TOKEN_KEY = '_token';
    private const FLASH_NEXT = '_flash';

    /** @var array<string, mixed> flash data readable during this request */
    private array $flashNow;

    private bool $dirty = false;

    private bool $invalidated = false;

    /** @var string[] previous ids to delete from the store when saving (regenerate/invalidate) */
    private array $obsoleteIds = [];

    /** @param array<string, mixed> $data */
    public function __construct(
        private string $id,
        private array $data = [],
        private readonly bool $existed = false,
    ) {
        // Age the flash data: what was flashed last request is readable now and dropped at save.
        $this->flashNow = is_array($data[self::FLASH_NEXT] ?? null) ? $data[self::FLASH_NEXT] : [];
        if (array_key_exists(self::FLASH_NEXT, $this->data)) {
            unset($this->data[self::FLASH_NEXT]);
            $this->dirty = true;
        }
    }

    public static function generateId(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function isValidId(mixed $id): bool
    {
        return is_string($id) && preg_match('/^[a-f0-9]{64}$/D', $id) === 1;
    }

    public function id(): string
    {
        return $this->id;
    }

    /** Whether the session was loaded from the store (vs. created during this request). */
    public function existed(): bool
    {
        return $this->existed;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function put(string $key, mixed $value): void
    {
        if (!array_key_exists($key, $this->data) || $this->data[$key] !== $value) {
            $this->data[$key] = $value;
            $this->dirty = true;
        }
    }

    public function forget(string $key): void
    {
        if (array_key_exists($key, $this->data)) {
            unset($this->data[$key]);
            $this->dirty = true;
        }
    }

    /** get() + forget(). */
    public function pull(string $key, mixed $default = null): mixed
    {
        $value = $this->get($key, $default);
        $this->forget($key);

        return $value;
    }

    /** @return array<string, mixed> stored values (without flash data) */
    public function all(): array
    {
        $data = $this->data;
        unset($data[self::FLASH_NEXT]);

        return $data;
    }

    /** @return array<string, mixed> everything to persist, including flash data for the next request */
    public function payload(): array
    {
        return $this->data;
    }

    /** Makes $value readable through getFlash($key) on the next request only. */
    public function flash(string $key, mixed $value): void
    {
        $next = $this->data[self::FLASH_NEXT] ?? [];
        $next[$key] = $value;
        $this->data[self::FLASH_NEXT] = $next;
        $this->dirty = true;
    }

    /** Flash data set during the previous request (or earlier in this one). */
    public function getFlash(string $key, mixed $default = null): mixed
    {
        return $this->data[self::FLASH_NEXT][$key] ?? $this->flashNow[$key] ?? $default;
    }

    /** Keeps this request's flash data for one more request (e.g. across a redirect). */
    public function reflash(): void
    {
        foreach ($this->flashNow as $key => $value) {
            if (!isset($this->data[self::FLASH_NEXT][$key])) {
                $this->flash($key, $value);
            }
        }
    }

    /** The CSRF token, generated on first use. */
    public function token(): string
    {
        $token = $this->data[self::TOKEN_KEY] ?? null;

        if (!is_string($token) || $token === '') {
            $token = $this->regenerateToken();
        }

        return $token;
    }

    public function hasToken(): bool
    {
        return is_string($this->data[self::TOKEN_KEY] ?? null) && $this->data[self::TOKEN_KEY] !== '';
    }

    public function regenerateToken(): string
    {
        $token = bin2hex(random_bytes(32));
        $this->put(self::TOKEN_KEY, $token);

        return $token;
    }

    /**
     * New session id, same data. Call on every privilege change (login, logout,
     * role change) so an id an attacker planted or saw beforehand is useless.
     */
    public function regenerate(): void
    {
        $this->obsoleteIds[] = $this->id;
        $this->id = self::generateId();
        $this->dirty = true;
    }

    /** Drops all data (flash too) and moves to a fresh id. */
    public function invalidate(): void
    {
        $this->data = [];
        $this->flashNow = [];
        $this->invalidated = true;
        $this->regenerate();
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    public function wasInvalidated(): bool
    {
        return $this->invalidated;
    }

    /** @return string[] */
    public function obsoleteIds(): array
    {
        return $this->obsoleteIds;
    }

    /** True when there's nothing to persist (no values and no pending flash data). */
    public function isEmpty(): bool
    {
        return $this->data === [];
    }

    /** @internal called by the manager after saving */
    public function markSaved(): void
    {
        $this->dirty = false;
        $this->obsoleteIds = [];
    }
}
