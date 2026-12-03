<?php

namespace Albert\App\Core;

use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\Exception\ValidationException;
use Albert\App\Core\Http\JsonResponse;
use Albert\App\Core\Http\MiddlewareInterface;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Router;
use Closure;
use JsonSerializable;
use Symfony\Component\HttpFoundation\Exception\RequestExceptionInterface;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Throwable;

class Kernel
{
    private Container $container;

    private EventListener $events;

    private Router $router;

    /** @var array<int, MiddlewareInterface|string> */
    private array $middleware = [];

    public function __construct(?Container $container = null, ?EventListener $events = null, ?Router $router = null)
    {
        $this->container = $container ?? new Container();
        $this->events = $events ?? new EventListener();
        $this->router = $router ?? new Router();

        $this->container->instance(Container::class, $this->container);
        $this->container->instance(EventListener::class, $this->events);
        $this->container->instance(Router::class, $this->router);
        $this->container->instance(self::class, $this);
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function events(): EventListener
    {
        return $this->events;
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function pushMiddleware(MiddlewareInterface|string $middleware): void
    {
        $this->middleware[] = $middleware;
    }

    public function handle(Request $request): Response
    {
        $this->events->dispatch('kernel.handling', $request);

        try {
            $response = $this->dispatch($request);
        } catch (Throwable $exception) {
            $this->events->dispatch('kernel.exception', $request, $exception);
            $response = $this->renderException($request, $exception);
        }

        $this->events->dispatch('kernel.handled', $request, $response);

        return $response;
    }

    public function run(): void
    {
        $request = Request::createFromGlobals();
        $response = $this->handle($request);
        $response->send();
    }

    /**
     * Global middleware wraps routing itself, so it also runs for unmatched (404)
     * requests: security headers, rate limiting / brute-force guards etc. must
     * not be skippable by requesting a URL that has no route.
     */
    private function dispatch(Request $request): Response
    {
        // Exceptions from routing/route middleware/controllers are rendered here, inside
        // the global middleware, so error responses still get security headers etc.
        $routing = function (Request $request): Response {
            try {
                return $this->route($request);
            } catch (Throwable $exception) {
                $this->events->dispatch('kernel.exception', $request, $exception);

                return $this->renderException($request, $exception);
            }
        };

        return $this->runMiddleware($request, $this->middleware, $routing);
    }

    private function route(Request $request): Response
    {
        $route = $this->router->match($request);

        if ($route === null) {
            $allowed = $this->router->allowedMethods($request);

            if ($allowed === []) {
                return $this->error($request, Response::HTTP_NOT_FOUND, 'Not Found');
            }

            $allow = ['Allow' => implode(', ', [...$allowed, 'OPTIONS'])];

            if ($request->getRealMethod() === 'OPTIONS') {
                return new Response('', Response::HTTP_NO_CONTENT, $allow);
            }

            return $this->error($request, Response::HTTP_METHOD_NOT_ALLOWED, 'Method Not Allowed', $allow);
        }

        $request->attributes->add($route->parameters());

        $destination = fn (Request $request): Response => $this->callAction($route->action(), $request);

        return $this->runMiddleware($request, $route->middlewares(), $destination);
    }

    private function runMiddleware(Request $request, array $middleware, Closure $destination): Response
    {
        $resolve = function (Closure $next, MiddlewareInterface|string $middleware) {
            return function (Request $request) use ($next, $middleware): Response {
                $arguments = [];
                if (is_string($middleware)) {
                    // "Class:arg1,arg2" passes string arguments after $next, e.g.
                    // Authorize::class . ':update-settings'. Class names never contain ':'.
                    [$class, $parameters] = array_pad(explode(':', $middleware, 2), 2, null);
                    $arguments = $parameters === null || $parameters === '' ? [] : explode(',', $parameters);
                    $middleware = $this->container->get($class);
                }

                return $middleware->handle($request, $next, ...$arguments);
            };
        };

        $pipeline = array_reduce(array_reverse($middleware), $resolve, $destination);

        return $pipeline($request);
    }

    private function callAction(mixed $action, Request $request): Response
    {
        if (is_array($action)) {
            [$class, $method] = $action;
            $result = $this->container->get($class)->$method($request);
        } else {
            $result = $action($request);
        }

        return match (true) {
            $result instanceof Response => $result,
            // Arrays and JsonSerializable values (e.g. a Model) become JSON.
            is_array($result), $result instanceof JsonSerializable => new JsonResponse($result),
            $result === null => new Response('', Response::HTTP_NO_CONTENT),
            default => new Response((string) $result),
        };
    }

    private function renderException(Request $request, Throwable $exception): Response
    {
        // HttpException messages are written for clients, so they're always shown.
        if ($exception instanceof HttpException) {
            $errors = $exception instanceof ValidationException ? $exception->errors() : [];

            return $this->error(
                $request,
                $exception->getStatusCode(),
                $exception->getMessage(),
                $exception->getHeaders(),
                $errors
            );
        }

        // Malformed input caught by HttpFoundation (e.g. ?page[]=1 read with get(),
        // a forged Host header) is the client's fault: 400, not 500.
        if ($exception instanceof RequestExceptionInterface) {
            return $this->error($request, Response::HTTP_BAD_REQUEST, 'Bad Request');
        }

        $debug = getenv('APP_DEBUG') === 'true';
        $message = $debug ? $exception->getMessage() : 'Internal Server Error';

        return $this->error($request, Response::HTTP_INTERNAL_SERVER_ERROR, $message);
    }

    /**
     * Plain-text error, or a JsonResponse::error() body when the client/route wants JSON.
     *
     * @param array<string, string> $headers
     * @param array<string, string[]> $errors
     */
    private function error(
        SymfonyRequest $request,
        int $status,
        string $message,
        array $headers = [],
        array $errors = []
    ): Response {
        if ($request instanceof Request && $request->wantsJson()) {
            return JsonResponse::error($status, $message, $errors, $headers);
        }

        return new Response($message, $status, $headers);
    }
}
