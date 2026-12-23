<?php

namespace Albert\App\Core\Auth\Middleware;

use Albert\App\Core\Auth\Gate;
use Albert\App\Core\Http\MiddlewareInterface;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level Gate check for abilities that don't need a model:
 *
 *     ->middleware(Authorize::class . ':view-admin')
 *
 * For per-model checks (does this user own this task?) call
 * $gate->authorize('update', $task) in the controller, after loading the model.
 */
class Authorize implements MiddlewareInterface
{
    public function __construct(private readonly Gate $gate)
    {
    }

    public function handle(Request $request, Closure $next, string $ability = ''): Response
    {
        $this->gate->authorize($ability);

        return $next($request);
    }
}
