<?php

namespace Albert\App\Core\Auth;

use Albert\App\Core\Database\Model;
use Albert\App\Core\Http\Exception\HttpException;
use Closure;
use ReflectionFunction;
use ReflectionNamedType;

/**
 * Authorization: abilities (closures) and policies (one class per model).
 *
 *     $gate->define('admin', fn (User $user) => $user->is_admin);
 *     $gate->policy(Task::class, TaskPolicy::class);   // TaskPolicy::update(User $user, Task $task)
 *
 *     $gate->authorize('update', $task);                // 403 unless allowed
 *     if ($gate->allows('admin')) { ... }
 *
 * Deny by default: an undefined ability, a missing policy method or a guest
 * (unless the callback's user parameter is nullable) is a "no".
 */
class Gate
{
    /** @var array<string, Closure> */
    private array $abilities = [];

    /** @var array<class-string, class-string|object> */
    private array $policies = [];

    /** @var Closure[] */
    private array $before = [];

    public function __construct(private readonly AuthManager $auth)
    {
    }

    public function define(string $ability, callable $callback): static
    {
        $this->abilities[$ability] = Closure::fromCallable($callback);

        return $this;
    }

    /** @param class-string<Model> $model */
    public function policy(string $model, string|object $policy): static
    {
        $this->policies[$model] = $policy;

        return $this;
    }

    /**
     * Runs before every check: return true/false to decide, null to fall through.
     * E.g. fn ($user, $ability) => $user?->is_admin ? true : null
     */
    public function before(callable $callback): static
    {
        $this->before[] = Closure::fromCallable($callback);

        return $this;
    }

    public function allows(string $ability, mixed ...$arguments): bool
    {
        return $this->check($this->auth->user(), $ability, $arguments);
    }

    public function denies(string $ability, mixed ...$arguments): bool
    {
        return !$this->allows($ability, ...$arguments);
    }

    /** @throws HttpException 403 (or 401 for guests) */
    public function authorize(string $ability, mixed ...$arguments): void
    {
        if ($this->allows($ability, ...$arguments)) {
            return;
        }

        throw $this->auth->check()
            ? new HttpException(403, 'This action is unauthorized.')
            : new HttpException(401, 'Unauthenticated.');
    }

    /** @param array<int, mixed> $arguments */
    public function forUser(?Model $user, string $ability, mixed ...$arguments): bool
    {
        return $this->check($user, $ability, $arguments);
    }

    /** @param array<int, mixed> $arguments */
    private function check(?Model $user, string $ability, array $arguments): bool
    {
        foreach ($this->before as $before) {
            $result = $before($user, $ability, ...$arguments);
            if ($result !== null) {
                return $result === true;
            }
        }

        $callback = $this->abilities[$ability] ?? null;
        if ($callback === null) {
            $callback = $this->policyCallback($ability, $arguments);
            if ($callback !== null && is_string($arguments[0])) {
                // authorize('create', Task::class): the policy method only takes the user.
                array_shift($arguments);
            }
        }

        if ($callback === null || ($user === null && !$this->acceptsGuests($callback))) {
            return false;
        }

        return $callback($user, ...$arguments) === true;
    }

    /** @param array<int, mixed> $arguments */
    private function policyCallback(string $ability, array $arguments): ?Closure
    {
        $subject = $arguments[0] ?? null;
        $class = $subject instanceof Model ? $subject::class : (is_string($subject) ? $subject : null);

        if ($class === null) {
            return null;
        }

        $policy = null;
        foreach ($this->policies as $model => $candidate) {
            if ($class === $model || is_subclass_of($class, $model)) {
                if (is_string($candidate)) {
                    $candidate = $this->policies[$model] = new $candidate();
                }
                $policy = $candidate;
                break;
            }
        }

        if ($policy === null) {
            return null;
        }

        // "view-any" → viewAny(); only public methods are reachable.
        $method = lcfirst(str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $ability))));

        return is_callable([$policy, $method]) ? Closure::fromCallable([$policy, $method]) : null;
    }

    private function acceptsGuests(Closure $callback): bool
    {
        $parameters = (new ReflectionFunction($callback))->getParameters();

        if ($parameters === []) {
            return true;
        }

        $type = $parameters[0]->getType();

        return $type === null || $type->allowsNull() || ($type instanceof ReflectionNamedType && $type->getName() === 'mixed');
    }
}
