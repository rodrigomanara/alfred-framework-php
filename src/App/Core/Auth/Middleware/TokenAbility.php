<?php

namespace Albert\App\Core\Auth\Middleware;

use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\MiddlewareInterface;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Requires the request's access token to carry every listed ability. Put it
 * after AuthenticateWithToken (e.g. that one on the group, this one per route):
 *
 *     ->middleware(TokenAbility::class . ':tasks:write')
 *
 * Session-authenticated users pass (abilities are a token concept); guests get a 401.
 */
class TokenAbility implements MiddlewareInterface
{
    public function __construct(private readonly AuthManager $auth)
    {
    }

    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        if (!$this->auth->check()) {
            throw new HttpException(Response::HTTP_UNAUTHORIZED, 'Unauthenticated.', ['WWW-Authenticate' => 'Bearer realm="api"']);
        }

        foreach ($abilities as $ability) {
            if (!$this->auth->tokenCan($ability)) {
                throw new HttpException(Response::HTTP_FORBIDDEN, "This token lacks the [{$ability}] ability.", [
                    'WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="' . $ability . '"',
                ]);
            }
        }

        return $next($request);
    }
}
