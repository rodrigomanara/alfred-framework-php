<?php

/**
 * Router for PHP's built-in development server. It mirrors docker/nginx.conf, so
 * pre-rendered pages (bin/console static:build) work without nginx:
 *
 *   php -S localhost:8000 -t public bin/dev-router.php      (from src/)
 *
 * /about -> public/about.html, / and /docs -> index.html, other existing files are served
 * as-is, everything else goes to the front controller. Dotfiles and .php files other than
 * index.php are never served. Development only: production uses nginx.
 */

use Albert\App\Core\Http\Middleware\SecurityHeadersMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;

$public = realpath(__DIR__ . '/../public');
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

$hidden = preg_match('#/\.#', $path) === 1 || str_contains($path, "\0");
if (!$hidden && $public !== false) {
    foreach ([$path, rtrim($path, '/') . '.html', rtrim($path, '/') . '/index.html'] as $candidate) {
        $file = realpath($public . $candidate);
        $servable = $file !== false && is_file($file) && str_starts_with($file, $public . '/');
        if (!$servable || str_ends_with($file, '.php')) {
            continue;
        }

        if (!str_ends_with($file, '.html')) {
            return false; // let the built-in server send it with the right MIME type
        }

        require __DIR__ . '/../vendor/autoload.php';
        $response = (new SecurityHeadersMiddleware())->handle(
            Request::createFromGlobals(),
            fn () => new Response((string) file_get_contents($file), 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-cache',
            ])
        );
        $response->send();

        return true;
    }
}

require $public . '/index.php';
