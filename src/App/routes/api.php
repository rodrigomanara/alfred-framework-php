<?php

/**
 * API routes. bootstrap-low-level.php loads this file inside
 * $router->group('/api', ..., ApiMiddleware::class), so every URI here is
 * prefixed with /api and gets JSON body parsing + JSON errors.
 *
 * The API is stateless: no session cookie, so no CSRF exposure. Protected
 * routes authenticate with a bearer token (AuthenticateWithToken) and check its
 * abilities (TokenAbility).
 */

use Albert\App\Http\Controllers\Api\AuthTokenController;
use Albert\App\Http\Controllers\Api\PostController;
use Albert\App\Http\Controllers\Api\TaskController;
use Albert\App\Core\Auth\Middleware\AuthenticateWithToken;
use Albert\App\Core\Auth\Middleware\TokenAbility;
use Albert\App\Core\GraphQL\GraphQLController;
use Albert\App\Core\Http\Router;

return function (Router $router): void {
    // Open demo resource (no auth): see the /demo page.
    $router->resource('/posts', PostController::class);

    // GraphQL endpoint; schema in App/graphql/schema.php.
    $router->post('/graphql', [GraphQLController::class, 'handle'], 'api.graphql');

    // Credentials → bearer token (throttled by LoginThrottle).
    $router->post('/auth/token', [AuthTokenController::class, 'issue'], 'api.auth.token');

    $router->group('/', function (Router $router): void {
        $router->get('/user', [AuthTokenController::class, 'me'], 'api.user');
        $router->delete('/auth/token', [AuthTokenController::class, 'revoke'], 'api.auth.token.revoke');

        // Example app: tasks:read for reads, tasks:write for writes.
        $routes = $router->resource('/tasks', TaskController::class);
        foreach ($routes as $action => $route) {
            $route->middleware(TokenAbility::class . (in_array($action, ['index', 'show'], true) ? ':tasks:read' : ':tasks:write'));
        }
    }, AuthenticateWithToken::class);
};
