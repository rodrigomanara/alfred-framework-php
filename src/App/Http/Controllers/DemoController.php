<?php

namespace Albert\App\Http\Controllers;

use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Router;
use Albert\App\Core\View\View;

/**
 * GET /demo — interactive tour of the framework: live REST, GraphQL, validation
 * and bearer-token calls from the browser (public/assets/demo.js), plus the
 * route table. Everything it calls is a real endpoint of this app.
 */
class DemoController
{
    public function __construct(private readonly View $view, private readonly Router $router)
    {
    }

    public function index(Request $request): Response
    {
        $routes = [];
        foreach ($this->router->all() as $route) {
            $action = $route->action();
            $routes[] = [
                'method' => $route->method(),
                'uri' => $route->uri(),
                'name' => $route->name(),
                'action' => is_array($action) ? self::shortName($action[0]) . '@' . $action[1] : 'Closure',
                'middleware' => array_map(
                    fn ($m) => is_string($m) ? self::shortName($m) : self::shortName($m::class),
                    $route->middlewares()
                ),
            ];
        }

        return new Response($this->view->render('demo/index.twig', ['routes' => $routes]));
    }

    /** "Albert\App\Core\Auth\Middleware\TokenAbility:tasks:read" → "TokenAbility:tasks:read" */
    private static function shortName(string $class): string
    {
        [$name, $arguments] = array_pad(explode(':', $class, 2), 2, null);
        $short = substr((string) strrchr('\\' . $name, '\\'), 1);

        return $arguments === null ? $short : $short . ':' . $arguments;
    }
}
