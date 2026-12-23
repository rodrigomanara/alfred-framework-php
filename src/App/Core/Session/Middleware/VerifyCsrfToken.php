<?php

namespace Albert\App\Core\Session\Middleware;

use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\MiddlewareInterface;
use Albert\App\Core\Session\Session;
use Albert\App\Core\Session\SessionManager;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CSRF protection for cookie-authenticated (session) routes. Runs after
 * StartSession in the "web" group.
 *
 * Every state-changing request (anything but GET/HEAD/OPTIONS) must carry the
 * session's token, as a `_token` form field ({{ csrf_field() }} in Twig) or an
 * `X-CSRF-Token` header (fetch/XHR; read it from {{ csrf_token() }}). Compared
 * in constant time. On top of that, requests a browser marks as cross-site
 * (Origin of another host, or Sec-Fetch-Site: cross-site) are refused outright.
 *
 * Failures are a 419 (token) or 403 (origin). The JSON API under /api doesn't
 * need this: it authenticates with bearer tokens, which browsers never attach
 * on their own.
 */
class VerifyCsrfToken implements MiddlewareInterface
{
    public const HEADER = 'X-CSRF-Token';
    public const FIELD = '_token';
    public const STATUS = 419;

    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(private readonly SessionManager $sessions)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // getRealMethod(): a method override header must not make a POST look "safe".
        if (in_array($request->getRealMethod(), self::SAFE_METHODS, true)) {
            return $next($request);
        }

        $session = $this->sessions->require();

        if (!$this->isSameOrigin($request)) {
            throw new HttpException(Response::HTTP_FORBIDDEN, 'Cross-site request blocked.');
        }

        // all()[...] rather than get(): get() throws on array input (_token[]=x).
        $token = $request->request->all()[self::FIELD] ?? $request->headers->get(self::HEADER);

        if (!$this->tokensMatch($session, $token)) {
            throw new HttpException(self::STATUS, 'Page expired (CSRF token mismatch). Reload the page and try again.');
        }

        $request->request->remove(self::FIELD);

        return $next($request);
    }

    private function tokensMatch(Session $session, mixed $token): bool
    {
        return is_string($token) && $session->hasToken() && hash_equals($session->token(), $token);
    }

    /**
     * Browsers send Origin on every cross-origin POST and Sec-Fetch-Site on all
     * requests (modern ones). Neither being present (curl, old browsers) is
     * allowed through to the token check, which is the real defence.
     */
    private function isSameOrigin(Request $request): bool
    {
        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        if ($fetchSite !== null && !in_array($fetchSite, ['same-origin', 'none'], true)) {
            return false;
        }

        $origin = $request->headers->get('Origin');
        if ($origin === null) {
            return true;
        }

        return strcasecmp($origin, $request->getSchemeAndHttpHost()) === 0;
    }
}
