<?php

namespace Albert\Tests\Http;

use Albert\App\Core\Http\Router;
use PHPUnit\Framework\TestCase;
use Albert\App\Core\Http\Request;

class RouterTest extends TestCase
{
    public function test_it_matches_a_static_route(): void
    {
        $router = new Router();
        $route = $router->get('/', fn () => 'home');

        $matched = $router->match(Request::create('/'));

        $this->assertSame($route, $matched);
    }

    public function test_it_extracts_route_parameters(): void
    {
        $router = new Router();
        $router->get('/hello/{name}', fn () => 'hi');

        $matched = $router->match(Request::create('/hello/Rodrigo'));

        $this->assertNotNull($matched);
        $this->assertSame(['name' => 'Rodrigo'], $matched->parameters());
    }

    public function test_it_returns_null_when_nothing_matches(): void
    {
        $router = new Router();
        $router->get('/', fn () => 'home');

        $this->assertNull($router->match(Request::create('/missing')));
    }

    public function test_it_does_not_match_a_different_http_method(): void
    {
        $router = new Router();
        $router->post('/posts', fn () => 'store');

        $this->assertNull($router->match(Request::create('/posts', 'GET')));
    }

    public function test_group_prefixes_uris_and_adds_middleware(): void
    {
        $router = new Router();
        $router->group('/api', function (Router $router) {
            $router->group('v1', function (Router $router) {
                $router->get('/posts', fn () => 'x')->middleware('Route');
            }, 'Inner');
        }, ['Outer']);
        $router->get('/after', fn () => 'y');

        [$posts, $after] = $router->all();
        $this->assertSame('/api/v1/posts', $posts->uri());
        $this->assertSame(['Outer', 'Inner', 'Route'], $posts->middlewares());
        $this->assertSame('/after', $after->uri());
        $this->assertSame([], $after->middlewares());
        $this->assertSame($posts, $router->match(Request::create('/api/v1/posts')));
    }

    public function test_resource_registers_rest_routes(): void
    {
        $router = new Router();
        $router->group('/api', fn (Router $router) => $router->resource('/posts', 'PostController'));

        $table = array_map(
            fn ($route) => [$route->method(), $route->uri(), $route->action()[1], $route->name()],
            $router->all()
        );

        $this->assertSame([
            ['GET', '/api/posts', 'index', 'api.posts.index'],
            ['POST', '/api/posts', 'store', 'api.posts.store'],
            ['GET', '/api/posts/{id}', 'show', 'api.posts.show'],
            ['PUT', '/api/posts/{id}', 'update', 'api.posts.update'],
            ['PATCH', '/api/posts/{id}', 'update', null],
            ['DELETE', '/api/posts/{id}', 'destroy', 'api.posts.destroy'],
        ], $table);
    }

    public function test_resource_only_registers_a_subset(): void
    {
        $router = new Router();
        $routes = $router->resource('/posts', 'PostController', ['index', 'show']);

        $this->assertSame(['index', 'show'], array_keys($routes));
        $this->assertCount(2, $router->all());
    }

    public function test_allowed_methods_lists_methods_for_a_path(): void
    {
        $router = new Router();
        $router->resource('/posts', 'PostController');

        $this->assertSame(['GET', 'PUT', 'PATCH', 'DELETE'], $router->allowedMethods(Request::create('/posts/5', 'POST')));
        $this->assertSame([], $router->allowedMethods(Request::create('/nope')));
    }
}
