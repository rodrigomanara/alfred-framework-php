<?php

namespace Albert\Tests\Security;

use Albert\App\Core\Http\Middleware\CorsMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Kernel;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** CORS must never grant a cross-origin page more than the configuration explicitly allows. */
class CorsSecurityTest extends TestCase
{
    private function send(CorsMiddleware $cors, Request $request): Response
    {
        $kernel = new Kernel();
        $kernel->pushMiddleware($cors);
        $kernel->router()->get('/api/me', fn () => ['secret' => 'x']);
        $kernel->router()->delete('/api/me', fn () => 'DELETED');

        return $kernel->handle($request);
    }

    private function get(CorsMiddleware $cors, string $origin): Response
    {
        $request = Request::create('/api/me');
        $request->headers->set('Origin', $origin);

        return $this->send($cors, $request);
    }

    public function test_wildcard_with_credentials_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CorsMiddleware(['*'], allowCredentials: true);
    }

    public function test_malformed_origin_config_is_refused(): void
    {
        foreach (['example.com', 'https://example.com/', 'https://*', 'https://ex*ample.com', 'null'] as $origin) {
            try {
                new CorsMiddleware([$origin]);
                $this->fail("Accepted invalid origin config: $origin");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_disallowed_and_look_alike_origins_get_no_cors_headers(): void
    {
        $cors = new CorsMiddleware(['https://app.example.com', 'https://*.trusted.com'], allowCredentials: true);

        foreach ([
            'https://evil.com',
            'http://app.example.com',            // scheme downgrade
            'https://app.example.com.evil.com',  // suffix trick
            'https://evilapp.example.com',
            'https://app.example.com:8443',      // different port = different origin
            'https://trusted.com',               // pattern needs a subdomain
            'https://eviltrusted.com',
            'https://x.trusted.com.evil.com',
            'null',
        ] as $origin) {
            $response = $this->get($cors, $origin);
            $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'), "Allowed: $origin");
            $this->assertFalse($response->headers->has('Access-Control-Allow-Credentials'), "Credentials: $origin");
        }
    }

    public function test_disallowed_preflight_never_runs_the_route_or_grants_access(): void
    {
        $request = Request::create('/api/me', 'OPTIONS');
        $request->headers->set('Origin', 'https://evil.com');
        $request->headers->set('Access-Control-Request-Method', 'DELETE');

        $response = $this->send(new CorsMiddleware(['https://app.test']), $request);

        $this->assertNotSame('DELETED', $response->getContent());
        $this->assertFalse($response->headers->has('Access-Control-Allow-Origin'));
        $this->assertFalse($response->headers->has('Access-Control-Allow-Methods'));
    }

    public function test_preflight_for_unlisted_method_or_header_is_not_granted(): void
    {
        $cors = new CorsMiddleware(['https://app.test'], allowedMethods: ['GET']);

        foreach ([['DELETE', 'Content-Type'], ['GET', 'X-Evil']] as [$method, $header]) {
            $request = Request::create('/api/me', 'OPTIONS');
            $request->headers->set('Origin', 'https://app.test');
            $request->headers->set('Access-Control-Request-Method', $method);
            $request->headers->set('Access-Control-Request-Headers', $header);

            $this->assertFalse(
                $this->send($cors, $request)->headers->has('Access-Control-Allow-Origin'),
                "$method / $header was granted"
            );
        }
    }

    public function test_wildcard_headers_only_echo_valid_header_tokens(): void
    {
        $request = Request::create('/api/me', 'OPTIONS');
        $request->headers->set('Origin', 'https://app.test');
        $request->headers->set('Access-Control-Request-Method', 'GET');
        $request->headers->set('Access-Control-Request-Headers', 'X-Ok, bad header, x;y=1');

        $response = $this->send(new CorsMiddleware(['https://app.test'], allowedHeaders: ['*']), $request);

        $this->assertSame('X-Ok', $response->headers->get('Access-Control-Allow-Headers'));
    }

    public function test_credentialed_response_never_sends_star(): void
    {
        $response = $this->get(new CorsMiddleware(['https://app.test'], allowCredentials: true), 'https://app.test');

        $this->assertSame('https://app.test', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertContains('Origin', $response->getVary());
    }
}
