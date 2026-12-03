<?php

namespace Albert\App\Core\Http;

class Route
{
    private array $parameters = [];

    private array $middleware = [];

    public function __construct(
        private readonly string $method,
        private readonly string $uri,
        private readonly mixed $action,
        private readonly ?string $name = null,
    ) {
    }

    public function method(): string
    {
        return $this->method;
    }

    public function uri(): string
    {
        return $this->uri;
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function action(): mixed
    {
        return $this->action;
    }

    public function parameters(): array
    {
        return $this->parameters;
    }

    public function middleware(array|string $middleware): self
    {
        $this->middleware = array_merge($this->middleware, (array) $middleware);

        return $this;
    }

    public function middlewares(): array
    {
        return $this->middleware;
    }

    /**
     * Returns matched parameters keyed by name, or null if the path doesn't match this route.
     */
    public function matches(string $path): ?array
    {
        if (!preg_match($this->compile(), $path, $matches)) {
            return null;
        }

        $parameters = array_filter($matches, fn ($key) => is_string($key), ARRAY_FILTER_USE_KEY);

        // Match against the raw path (so an encoded "%2F" can't split a segment),
        // then hand controllers the decoded value.
        return array_map('rawurldecode', $parameters);
    }

    /**
     * Builds the route regex. Literal parts of the URI are preg_quote()d so a "."
     * or other metacharacter in a route definition only ever matches itself.
     */
    private function compile(): string
    {
        $uri = $this->uri === '/' ? '/' : rtrim($this->uri, '/');
        $parts = preg_split('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', $uri, -1, PREG_SPLIT_DELIM_CAPTURE);

        $pattern = '';
        foreach ($parts as $i => $part) {
            // preg_split with DELIM_CAPTURE alternates: literal, name, literal, name, ...
            $pattern .= $i % 2 === 0 ? preg_quote($part, '#') : '(?P<' . $part . '>[^/]+)';
        }

        return '#^' . $pattern . '$#D';
    }

    public function bindParameters(array $parameters): void
    {
        $this->parameters = $parameters;
    }
}
