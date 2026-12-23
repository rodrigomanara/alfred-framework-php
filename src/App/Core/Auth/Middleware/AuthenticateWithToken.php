<?php

namespace Albert\App\Core\Auth\Middleware;

use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\TokenRepository;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\MiddlewareInterface;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer-token authentication for API routes:
 *
 *     Authorization: Bearer alb_…
 *
 * Missing/invalid/expired tokens get a 401 with WWW-Authenticate (RFC 6750).
 * The token is only accepted from the Authorization header — never from the
 * query string, where it would end up in access logs and Referer headers.
 * Stateless: no session, no cookie, so no CSRF exposure.
 *
 * Pass abilities to require them all: AuthenticateWithToken::class . ':tasks:write'
 * (403 if the token lacks one).
 */
class AuthenticateWithToken implements MiddlewareInterface
{
    public function __construct(private readonly AuthManager $auth, private readonly TokenRepository $tokens)
    {
    }

    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $header = (string) $request->headers->get('Authorization', '');

        if (!preg_match('/^Bearer\s+(\S+)$/Di', trim($header), $matches)) {
            throw $this->unauthenticated($header === '' ? null : 'invalid_request');
        }

        $token = $this->tokens->find($matches[1]);
        $user = $token === null ? null : $this->auth->userModel()::find($token->user_id);

        if ($token === null || $user === null) {
            throw $this->unauthenticated('invalid_token');
        }

        foreach ($abilities as $ability) {
            if (!$token->can($ability)) {
                throw new HttpException(Response::HTTP_FORBIDDEN, "This token lacks the [{$ability}] ability.", [
                    'WWW-Authenticate' => 'Bearer error="insufficient_scope", scope="' . $ability . '"',
                ]);
            }
        }

        $this->auth->actingAs($user, $token);

        try {
            return $next($request);
        } finally {
            $this->auth->reset();
        }
    }

    private function unauthenticated(?string $error): HttpException
    {
        $challenge = 'Bearer realm="api"' . ($error !== null ? ', error="' . $error . '"' : '');

        return new HttpException(Response::HTTP_UNAUTHORIZED, 'Unauthenticated.', ['WWW-Authenticate' => $challenge]);
    }
}
