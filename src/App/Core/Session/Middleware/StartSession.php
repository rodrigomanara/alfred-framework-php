<?php

namespace Albert\App\Core\Session\Middleware;

use Albert\App\Core\Http\Exception\ValidationException;
use Albert\App\Core\Http\MiddlewareInterface;
use Albert\App\Core\Http\RedirectResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Session\Session;
use Albert\App\Core\Session\SessionManager;
use Closure;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response;

/**
 * Loads the session from its cookie, exposes it as $request->session() (and
 * SessionManager::current()), saves it after the action, and sets/clears the
 * cookie. First middleware of the "web" group (see App/routes/web.php).
 *
 * Lazy: a visitor who never gets anything stored (no login, no flash, no CSRF
 * token rendered) gets no cookie and costs no session write.
 *
 * HTML form ergonomics: a ValidationException thrown by the action (for a non-JSON
 * request) becomes a 303 back to the form, with the errors and the old input
 * (minus password fields) flashed for the next request — see the errors()/old()
 * Twig functions.
 */
class StartSession implements MiddlewareInterface
{
    /** Never flashed back into forms. */
    private const SENSITIVE_INPUT = ['password', 'password_confirmation', 'current_password', '_token'];

    public function __construct(private readonly SessionManager $sessions)
    {
    }

    public function handle(SymfonyRequest $request, Closure $next): Response
    {
        $config = $this->sessions->config();
        $cookieName = $config->cookieName($request->isSecure());
        $incomingId = $request->cookies->get($cookieName);

        $session = $this->sessions->load($incomingId);
        $request->attributes->set(Request::SESSION_ATTRIBUTE, $session);
        $this->sessions->setCurrent($session);

        try {
            try {
                $response = $next($request);
            } catch (ValidationException $e) {
                if ($request instanceof Request && $request->wantsJson()) {
                    throw $e;
                }
                $response = $this->redirectBackWithErrors($request, $session, $e);
            }

            $this->sessions->save($session);
        } finally {
            $this->sessions->setCurrent(null);
        }

        $this->syncCookie($request, $response, $session, $incomingId, $cookieName);

        return $response;
    }

    private function redirectBackWithErrors(SymfonyRequest $request, Session $session, ValidationException $e): Response
    {
        $input = $request->request->all();
        foreach (array_keys($input) as $key) {
            if (in_array(strtolower((string) $key), self::SENSITIVE_INPUT, true) || !is_scalar($input[$key])) {
                unset($input[$key]);
            }
        }

        $session->flash('errors', $e->errors());
        $session->flash('old', $input);

        return RedirectResponse::back($request);
    }

    private function syncCookie(
        SymfonyRequest $request,
        Response $response,
        Session $session,
        mixed $incomingId,
        string $cookieName
    ): void {
        $config = $this->sessions->config();
        $stored = $this->sessions->isStored($session);

        if ($stored && $session->id() !== $incomingId) {
            // New or regenerated session: hand the browser its (new) id.
            $response->headers->setCookie(new Cookie(
                $cookieName,
                $session->id(),
                0,                      // browser-session cookie; idle timeout is enforced server-side
                '/',
                null,                   // host-only (required for the __Host- prefix)
                $config->isSecure($request->isSecure()),
                true,                   // HttpOnly: page scripts can't read it
                false,
                $config->sameSite,
            ));
        } elseif (!$stored && $incomingId !== null) {
            // Logged out / emptied / unknown id: tell the browser to drop the cookie.
            $response->headers->clearCookie(
                $cookieName,
                '/',
                null,
                $config->isSecure($request->isSecure()),
                true,
                $config->sameSite
            );
        }

        if ($stored && !$this->hasExplicitCaching($response)) {
            // Per-user content: never let a shared cache store it.
            $response->headers->set('Cache-Control', 'no-cache, private');
        }
    }

    private function hasExplicitCaching(Response $response): bool
    {
        foreach (['public', 'max-age', 's-maxage', 'no-store'] as $directive) {
            if ($response->headers->hasCacheControlDirective($directive)) {
                return true;
            }
        }

        return false;
    }
}
