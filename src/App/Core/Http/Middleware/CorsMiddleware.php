<?php

namespace Albert\App\Core\Http\Middleware;

use Albert\App\Core\Http\MiddlewareInterface;
use Albert\App\Core\Http\Response as PreflightResponse;
use Closure;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cross-Origin Resource Sharing. Registered globally (so preflights for any path,
 * including ones that would 404/405, are answered here) but only acts on paths
 * matching $paths (default /api/*).
 *
 * Secure by default: with no allowed origins it adds nothing, so browsers keep
 * enforcing same-origin. Origins are matched exactly ("https://app.example.com"),
 * or by a subdomain pattern ("https://*.example.com"), or "*" for any origin.
 * "*" cannot be combined with credentials: that would let any website make
 * cookie-authenticated requests and read the responses.
 *
 * A disallowed origin gets a normal response without CORS headers, which the
 * browser then refuses to expose to the calling page.
 */
class CorsMiddleware implements MiddlewareInterface
{
    /** @var string[] */
    private readonly array $allowedMethods;

    /**
     * @param string[] $allowedOrigins exact origins, "https://*.example.com" patterns, or ["*"]
     * @param string[] $allowedMethods methods a preflight may ask for
     * @param string[] $allowedHeaders request headers a preflight may ask for; ["*"] = any
     * @param string[] $exposedHeaders response headers readable by the calling page
     * @param string[] $paths path patterns this applies to; a trailing "*" is a prefix match
     */
    public function __construct(
        private readonly array $allowedOrigins = [],
        array $allowedMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
        private readonly array $allowedHeaders = ['Content-Type', 'Authorization', 'X-Requested-With'],
        private readonly array $exposedHeaders = ['Location'],
        private readonly int $maxAge = 600,
        private readonly bool $allowCredentials = false,
        private readonly array $paths = ['/api', '/api/*'],
    ) {
        if ($allowCredentials && in_array('*', $allowedOrigins, true)) {
            throw new InvalidArgumentException(
                'CORS: allowed origin "*" cannot be combined with credentials; list the trusted origins instead.'
            );
        }

        foreach ($allowedOrigins as $origin) {
            if ($origin !== '*' && !preg_match('#^https?://(\*\.)?[A-Za-z0-9.-]+(:\d+)?$#D', $origin)) {
                throw new InvalidArgumentException(sprintf(
                    'CORS: invalid allowed origin [%s]; expected e.g. https://app.example.com, '
                    . 'https://*.example.com or *.',
                    $origin
                ));
            }
        }

        $this->allowedMethods = array_map('strtoupper', $allowedMethods);
    }

    /** Builds the middleware from CORS_* env vars; CORS_ALLOWED_ORIGINS unset/empty = disabled. */
    public static function fromEnv(): self
    {
        $list = static function (string $key, array $default): array {
            $value = getenv($key);
            if ($value === false) {
                return $default;
            }

            return array_values(array_filter(array_map('trim', explode(',', $value)), fn ($v) => $v !== ''));
        };

        $maxAge = getenv('CORS_MAX_AGE');

        return new self(
            $list('CORS_ALLOWED_ORIGINS', []),
            $list('CORS_ALLOWED_METHODS', ['GET', 'POST', 'PUT', 'PATCH', 'DELETE']),
            $list('CORS_ALLOWED_HEADERS', ['Content-Type', 'Authorization', 'X-Requested-With']),
            $list('CORS_EXPOSED_HEADERS', ['Location']),
            $maxAge === false ? 600 : max(0, (int) $maxAge),
            getenv('CORS_ALLOW_CREDENTIALS') === 'true',
            $list('CORS_PATHS', ['/api', '/api/*']),
        );
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->allowedOrigins === [] || !$this->appliesTo($request->getPathInfo())) {
            return $next($request);
        }

        $origin = $request->headers->get('Origin');

        if ($this->isPreflight($request)) {
            return $this->preflight($request, (string) $origin);
        }

        $response = $next($request);

        // The response varies by Origin unless it's the same "*" for everyone;
        // without this a shared cache could serve one origin's CORS headers to another.
        if (!$this->isWildcard()) {
            $response->setVary('Origin', false);
        }

        if ($origin !== null && $this->isAllowedOrigin($origin)) {
            $this->addOriginHeaders($response, $origin);

            if ($this->exposedHeaders !== []) {
                $response->headers->set('Access-Control-Expose-Headers', implode(', ', $this->exposedHeaders));
            }
        }

        return $response;
    }

    private function isPreflight(Request $request): bool
    {
        return $request->getRealMethod() === 'OPTIONS'
            && $request->headers->has('Origin')
            && $request->headers->has('Access-Control-Request-Method');
    }

    /** Preflights are answered here and never reach routing or the controller. */
    private function preflight(Request $request, string $origin): Response
    {
        // The framework's own Response: the Kernel pipeline is typed to it.
        $response = new PreflightResponse('', Response::HTTP_NO_CONTENT);
        $response->setVary(['Origin', 'Access-Control-Request-Method', 'Access-Control-Request-Headers']);

        $method = strtoupper((string) $request->headers->get('Access-Control-Request-Method'));
        $requestedHeaders = $this->parseList((string) $request->headers->get('Access-Control-Request-Headers', ''));

        // Anything not allowed: answer without CORS headers, so the browser blocks the real request.
        if (!$this->isAllowedOrigin($origin) || !in_array($method, $this->allowedMethods, true)) {
            return $response;
        }

        if (!in_array('*', $this->allowedHeaders, true)) {
            $allowed = array_map('strtolower', $this->allowedHeaders);
            foreach ($requestedHeaders as $header) {
                if (!in_array(strtolower($header), $allowed, true)) {
                    return $response;
                }
            }
        }

        $this->addOriginHeaders($response, $origin);
        $response->headers->set('Access-Control-Allow-Methods', implode(', ', $this->allowedMethods));

        // Echo the requested headers rather than sending "*", which browsers ignore on credentialed requests.
        if ($requestedHeaders !== []) {
            $response->headers->set('Access-Control-Allow-Headers', implode(', ', $requestedHeaders));
        }

        if ($this->maxAge > 0) {
            $response->headers->set('Access-Control-Max-Age', (string) $this->maxAge);
        }

        return $response;
    }

    private function addOriginHeaders(Response $response, string $origin): void
    {
        $response->headers->set(
            'Access-Control-Allow-Origin',
            $this->isWildcard() ? '*' : $origin
        );

        if ($this->allowCredentials) {
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        }
    }

    private function isWildcard(): bool
    {
        return in_array('*', $this->allowedOrigins, true);
    }

    private function isAllowedOrigin(string $origin): bool
    {
        if ($this->isWildcard()) {
            return true;
        }

        foreach ($this->allowedOrigins as $allowed) {
            if (strcasecmp($allowed, $origin) === 0) {
                return true;
            }

            // "https://*.example.com" matches one or more subdomain labels, never the
            // bare domain and never a look-alike such as "https://evil-example.com".
            if (str_contains($allowed, '://*.')) {
                [$scheme, $host] = explode('://*.', $allowed, 2);
                $pattern = '#^' . preg_quote($scheme, '#') . '://([A-Za-z0-9-]+\.)+' . preg_quote($host, '#') . '$#Di';

                if (preg_match($pattern, $origin)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function appliesTo(string $path): bool
    {
        foreach ($this->paths as $pattern) {
            if (str_ends_with($pattern, '*')) {
                if (str_starts_with($path, substr($pattern, 0, -1))) {
                    return true;
                }
            } elseif (rtrim($path, '/') === rtrim($pattern, '/') || $path === $pattern) {
                return true;
            }
        }

        return false;
    }

    /**
     * Header names from Access-Control-Request-Headers; anything that isn't an RFC 9110
     * token is dropped, since these may be echoed back in Access-Control-Allow-Headers.
     *
     * @return string[]
     */
    private function parseList(string $value): array
    {
        $names = array_map('trim', explode(',', $value));
        $token = "/^[A-Za-z0-9!#$%&'*+.^_`|~-]+$/D";

        return array_values(array_filter($names, fn ($name) => preg_match($token, $name) === 1));
    }
}
