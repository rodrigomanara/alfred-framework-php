<?php

namespace Albert\App\Core\Http\Middleware;

use Albert\App\Core\Http\MiddlewareInterface;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a baseline set of security headers to every response and strips
 * stack-fingerprinting headers. Headers a controller already set are kept,
 * so a route can loosen e.g. the CSP for itself.
 */
class SecurityHeadersMiddleware implements MiddlewareInterface
{
    /** @param array<string, string> $headers */
    public function __construct(
        private readonly array $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self'; object-src 'none'",
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ],
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach ($this->headers as $name => $value) {
            if (!$response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if ($request->isSecure() && !$response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        $response->headers->remove('X-Powered-By');

        return $response;
    }
}
