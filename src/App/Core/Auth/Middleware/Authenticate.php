<?php

namespace Albert\App\Core\Auth\Middleware;

use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\MiddlewareInterface;
use Albert\App\Core\Http\RedirectResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Session\SessionManager;
use Closure;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session-authenticated routes (needs StartSession before it). Guests get a
 * redirect to the login page — remembering the page they wanted, for GETs — or
 * a 401 when they asked for JSON.
 *
 *     $router->get('/tasks', [TaskController::class, 'index'])->middleware(Authenticate::class);
 *     ->middleware(Authenticate::class . ':/signin')   // custom login URL
 */
class Authenticate implements MiddlewareInterface
{
    public function __construct(private readonly AuthManager $auth, private readonly SessionManager $sessions)
    {
    }

    public function handle(SymfonyRequest $request, Closure $next, string $loginPath = '/login'): Response
    {
        if ($this->auth->check()) {
            return $next($request);
        }

        if ($request instanceof Request && $request->wantsJson()) {
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Unauthenticated.');
        }

        if ($request->getRealMethod() === 'GET') {
            $this->sessions->require()->put(
                AuthManager::INTENDED_KEY,
                RedirectResponse::safePath($request->getRequestUri(), '/')
            );
        }

        return RedirectResponse::to(RedirectResponse::safePath($loginPath, '/login'));
    }
}
