<?php

namespace Albert\App\Core\Http;

class Router
{
    /** @var Route[] */
    private array $routes = [];

    /**
     * Stack of active group() calls: each entry is [prefix, middleware].
     *
     * @var array<int, array{0: string, 1: array<int, mixed>}>
     */
    private array $groups = [];

    /**
     * Registers the routes added inside $routes under a URI prefix and/or extra
     * middleware. Groups nest; outer group middleware runs before inner, and both
     * run before middleware added on the route itself.
     *
     *   $router->group('/api', function (Router $router) {
     *       $router->resource('/posts', PostController::class);
     *   }, ApiMiddleware::class);
     */
    public function group(string $prefix, callable $routes, array|string|MiddlewareInterface $middleware = []): void
    {
        $this->groups[] = ['/' . trim($prefix, '/'), is_array($middleware) ? $middleware : [$middleware]];

        try {
            $routes($this);
        } finally {
            array_pop($this->groups);
        }
    }

    /**
     * Registers the conventional REST routes for a resource controller:
     *
     *   GET    {uri}          index     POST   {uri}          store
     *   GET    {uri}/{id}     show      PUT    {uri}/{id}     update
     *   PATCH  {uri}/{id}     update    DELETE {uri}/{id}     destroy
     *
     * Route names are the full URI dotted, e.g. "api.posts.show". Pass $only to
     * register a subset, e.g. ['index', 'show'] for a read-only resource.
     *
     * @param string[] $only
     * @return Route[] keyed by "<action>" ("update" is the PUT route, "update.patch" the PATCH one)
     */
    public function resource(string $uri, string $controller, array $only = []): array
    {
        $uri = '/' . trim($uri, '/');
        $name = trim(str_replace(['/', '{', '}'], ['.', '', ''], $this->prefix() . $uri), '.');
        $wanted = fn (string $action) => $only === [] || in_array($action, $only, true);

        $routes = [];
        if ($wanted('index')) {
            $routes['index'] = $this->get($uri, [$controller, 'index'], "{$name}.index");
        }
        if ($wanted('store')) {
            $routes['store'] = $this->post($uri, [$controller, 'store'], "{$name}.store");
        }
        if ($wanted('show')) {
            $routes['show'] = $this->get("{$uri}/{id}", [$controller, 'show'], "{$name}.show");
        }
        if ($wanted('update')) {
            $routes['update'] = $this->put("{$uri}/{id}", [$controller, 'update'], "{$name}.update");
            $routes['update.patch'] = $this->patch("{$uri}/{id}", [$controller, 'update']);
        }
        if ($wanted('destroy')) {
            $routes['destroy'] = $this->delete("{$uri}/{id}", [$controller, 'destroy'], "{$name}.destroy");
        }

        return $routes;
    }

    public function get(string $uri, callable|array $action, ?string $name = null): Route
    {
        return $this->addRoute('GET', $uri, $action, $name);
    }

    public function post(string $uri, callable|array $action, ?string $name = null): Route
    {
        return $this->addRoute('POST', $uri, $action, $name);
    }

    public function put(string $uri, callable|array $action, ?string $name = null): Route
    {
        return $this->addRoute('PUT', $uri, $action, $name);
    }

    public function patch(string $uri, callable|array $action, ?string $name = null): Route
    {
        return $this->addRoute('PATCH', $uri, $action, $name);
    }

    public function delete(string $uri, callable|array $action, ?string $name = null): Route
    {
        return $this->addRoute('DELETE', $uri, $action, $name);
    }

    private function addRoute(string $method, string $uri, callable|array $action, ?string $name): Route
    {
        $uri = $this->prefix() . '/' . ltrim($uri, '/');
        $route = new Route($method, $uri === '/' ? '/' : rtrim($uri, '/'), $action, $name);

        foreach ($this->groups as [, $middleware]) {
            if ($middleware !== []) {
                $route->middleware($middleware);
            }
        }

        $this->routes[] = $route;

        return $route;
    }

    /** @return Route[] */
    public function all(): array
    {
        return $this->routes;
    }

    private function prefix(): string
    {
        $prefix = '';
        foreach ($this->groups as [$groupPrefix]) {
            $prefix .= $groupPrefix === '/' ? '' : $groupPrefix;
        }

        return $prefix;
    }

    /**
     * Methods that have a route for this request's path (used for 405 + Allow
     * when the path exists but not for the requested method).
     *
     * @return string[]
     */
    public function allowedMethods(Request $request): array
    {
        $path = $this->normalisePath($request->getPathInfo());
        $methods = [];

        foreach ($this->routes as $route) {
            if (!in_array($route->method(), $methods, true) && $route->matches($path) !== null) {
                $methods[] = $route->method();
            }
        }

        return $methods;
    }

    private function normalisePath(string $path): string
    {
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    public function match(Request $request): ?Route
    {
        // getRealMethod(), not getMethod(): Symfony's getMethod() honours the
        // X-HTTP-Method-Override header on any POST, letting a POST reach
        // DELETE/PUT routes past method-based proxy/WAF/ACL rules.
        $method = $request->getRealMethod();
        $path = $this->normalisePath($request->getPathInfo());

        foreach ($this->routes as $route) {
            if ($route->method() !== $method) {
                continue;
            }

            $parameters = $route->matches($path);

            if ($parameters !== null) {
                $route->bindParameters($parameters);

                return $route;
            }
        }

        return null;
    }
}
