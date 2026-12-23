<?php

namespace Albert\App\Core\Auth\Middleware;

use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Http\MiddlewareInterface;
use Albert\App\Core\Http\RedirectResponse;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guest-only pages (login, register): logged-in users are sent to $home.
 *
 *     ->middleware(RedirectIfAuthenticated::class . ':/dashboard')
 */
class RedirectIfAuthenticated implements MiddlewareInterface
{
    public function __construct(private readonly AuthManager $auth)
    {
    }

    public function handle(Request $request, Closure $next, string $home = '/'): Response
    {
        if ($this->auth->check()) {
            return RedirectResponse::to(RedirectResponse::safePath($home));
        }

        return $next($request);
    }
}
