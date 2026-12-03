<?php

use Albert\App\Http\Controllers\AccountController;
use Albert\App\Http\Controllers\Auth\LoginController;
use Albert\App\Http\Controllers\Auth\RegisterController;
use Albert\App\Http\Controllers\DemoController;
use Albert\App\Http\Controllers\HomeController;
use Albert\App\Http\Controllers\TaskController;
use Albert\App\Core\Auth\Middleware\Authenticate;
use Albert\App\Core\Auth\Middleware\RedirectIfAuthenticated;
use Albert\App\Core\Http\Router;
use Albert\App\Core\Session\Middleware\StartSession;
use Albert\App\Core\Session\Middleware\VerifyCsrfToken;

return function (Router $router): void {
    // Stateless pages: no session, no cookie.
    $router->get('/', [HomeController::class, 'index'], 'home');
    $router->get('/hello/{name}', [HomeController::class, 'hello'], 'hello');

    // The "web" group: server-side session + CSRF protection on every POST.
    // Needs the sessions table (bin/console migrate).
    $router->group('/', function (Router $router): void {
        $router->get('/demo', [DemoController::class, 'index'], 'demo');

        // Guests only.
        $router->group('/', function (Router $router): void {
            $router->get('/login', [LoginController::class, 'show'], 'login');
            $router->post('/login', [LoginController::class, 'login']);
            $router->get('/register', [RegisterController::class, 'show'], 'register');
            $router->post('/register', [RegisterController::class, 'register']);
        }, RedirectIfAuthenticated::class . ':' . LoginController::HOME);

        // Logged-in users only (guests are redirected to /login and brought back afterwards).
        $router->group('/', function (Router $router): void {
            $router->post('/logout', [LoginController::class, 'logout'], 'logout');

            // Example app: task list (App\Models\Task, App\Policies\TaskPolicy).
            $router->get('/tasks', [TaskController::class, 'index'], 'tasks.index');
            $router->post('/tasks', [TaskController::class, 'store'], 'tasks.store');
            $router->get('/tasks/{id}/edit', [TaskController::class, 'edit'], 'tasks.edit');
            $router->post('/tasks/{id}', [TaskController::class, 'update'], 'tasks.update');
            $router->post('/tasks/{id}/toggle', [TaskController::class, 'toggle'], 'tasks.toggle');
            $router->post('/tasks/{id}/delete', [TaskController::class, 'destroy'], 'tasks.destroy');

            // API tokens for /api/tasks.
            $router->get('/account/tokens', [AccountController::class, 'tokens'], 'account.tokens');
            $router->post('/account/tokens', [AccountController::class, 'create'], 'account.tokens.create');
            $router->post('/account/tokens/{id}/revoke', [AccountController::class, 'revoke'], 'account.tokens.revoke');
        }, Authenticate::class);
    }, [StartSession::class, VerifyCsrfToken::class]);
};
