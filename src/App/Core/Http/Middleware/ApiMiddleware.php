<?php

namespace Albert\App\Core\Http\Middleware;

use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\MiddlewareInterface;
use Albert\App\Core\Http\Response;
use Closure;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Put on API routes (usually via $router->group('/api', ..., ApiMiddleware::class)):
 *  - marks the request as JSON, so the Kernel renders 4xx/5xx errors as JSON;
 *  - requires a JSON Content-Type for request bodies (415 otherwise) and parses the
 *    body into $request->request, so controllers can read $request->request->all()
 *    (or call $request->json() directly). Malformed JSON is a 400;
 *  - marks responses as private/no-store unless the controller set its own caching.
 */
class ApiMiddleware implements MiddlewareInterface
{
    private const BODY_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $request->setRequestFormat('json');

        if (in_array($request->getRealMethod(), self::BODY_METHODS, true) && $request->getContent() !== '') {
            if (!$request instanceof \Albert\App\Core\Http\Request || !$request->isJson()) {
                throw new HttpException(
                    Response::HTTP_UNSUPPORTED_MEDIA_TYPE,
                    'Request body must be JSON (Content-Type: application/json).'
                );
            }

            $request->request->replace($request->json());
        }

        $response = $next($request);

        if (!$this->hasExplicitCaching($response)) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    /** Symfony always reports a computed Cache-Control, so look for directives a controller would set. */
    private function hasExplicitCaching(SymfonyResponse $response): bool
    {
        foreach (['public', 'max-age', 's-maxage', 'no-store'] as $directive) {
            if ($response->headers->hasCacheControlDirective($directive)) {
                return true;
            }
        }

        return $response->headers->has('Expires');
    }
}
