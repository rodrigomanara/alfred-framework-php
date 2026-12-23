<?php

namespace Albert\Tests\Http;

use Albert\App\Core\Http\Middleware\ApiMiddleware;
use Albert\App\Core\Http\Middleware\CorsMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Router;
use Albert\App\Core\Kernel;
use PHPUnit\Framework\TestCase;

class CorsTest extends TestCase
{
    private function kernel(CorsMiddleware $cors): Kernel
    {
        $kernel = new Kernel();
        $kernel->pushMiddleware($cors);
        $kernel->router()->group('/api', function (Router $router) {
            $router->get('/posts', fn () => ['data' => []]);
            $router->post('/posts', fn () => new Response('created', 201, ['Location' => '/api/posts/1']));
        }, ApiMiddleware::class);
        $kernel->router()->get('/page', fn () => 'html');

        return $kernel;
    }

    private function send(CorsMiddleware $cors, string $method, string $uri, array $headers = []): Response
    {
        $request = Request::create($uri, $method);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $this->kernel($cors)->handle($request);
    }

    private function preflight(CorsMiddleware $cors, string $origin, string $method = 'POST', string $headers = 'Content-Type'): Response
    {
        return $this->send($cors, 'OPTIONS', '/api/posts', [
            'Origin' => $origin,
            'Access-Control-Request-Method' => $method,
            'Access-Control-Request-Headers' => $headers,
        ]);
    }

    public function test_disabled_by_default(): void
    {
        $response = $this->send(new CorsMiddleware(), 'GET', '/api/posts', ['Origin' => 'https://app.test']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    public function test_allowed_origin_gets_headers_on_actual_request(): void
    {
        $cors = new CorsMiddleware(['https://app.test']);
        $response = $this->send($cors, 'POST', '/api/posts', ['Origin' => 'https://app.test']);

        $this->assertSame('https://app.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('Location', $response->headers->get('Access-Control-Expose-Headers'));
        $this->assertContains('Origin', $response->getVary());
        $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
    }

    public function test_preflight_is_answered_without_running_the_route(): void
    {
        $response = $this->preflight(new CorsMiddleware(['https://app.test'], maxAge: 3600), 'https://app.test');

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('https://app.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('GET, POST, PUT, PATCH, DELETE', $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertSame('Content-Type', $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame('3600', $response->headers->get('Access-Control-Max-Age'));
    }

    public function test_preflight_for_unknown_api_path_is_still_answered(): void
    {
        $response = $this->send(new CorsMiddleware(['https://app.test']), 'OPTIONS', '/api/nope', [
            'Origin' => 'https://app.test',
            'Access-Control-Request-Method' => 'GET',
        ]);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('https://app.test', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_cors_headers_are_on_error_responses(): void
    {
        $response = $this->send(new CorsMiddleware(['https://app.test']), 'DELETE', '/api/posts', [
            'Origin' => 'https://app.test',
        ]);

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('https://app.test', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_wildcard_origin_sends_star_without_vary(): void
    {
        $response = $this->send(new CorsMiddleware(['*']), 'GET', '/api/posts', ['Origin' => 'https://any.test']);

        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotContains('Origin', $response->getVary());
    }

    public function test_subdomain_pattern(): void
    {
        $cors = new CorsMiddleware(['https://*.example.com']);

        foreach (['https://app.example.com', 'https://a.b.example.com'] as $origin) {
            $this->assertSame($origin, $this->send($cors, 'GET', '/api/posts', ['Origin' => $origin])
                ->headers->get('Access-Control-Allow-Origin'), $origin);
        }
    }

    public function test_credentials_flag(): void
    {
        $cors = new CorsMiddleware(['https://app.test'], allowCredentials: true);
        $response = $this->send($cors, 'GET', '/api/posts', ['Origin' => 'https://app.test']);

        $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
    }

    public function test_paths_outside_scope_are_untouched(): void
    {
        $response = $this->send(new CorsMiddleware(['*']), 'GET', '/page', ['Origin' => 'https://any.test']);

        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    public function test_from_env(): void
    {
        putenv('CORS_ALLOWED_ORIGINS=https://a.test, https://b.test');
        putenv('CORS_MAX_AGE=60');

        try {
            $response = $this->preflight(CorsMiddleware::fromEnv(), 'https://b.test');
        } finally {
            putenv('CORS_ALLOWED_ORIGINS');
            putenv('CORS_MAX_AGE');
        }

        $this->assertSame('https://b.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('60', $response->headers->get('Access-Control-Max-Age'));
    }
}
