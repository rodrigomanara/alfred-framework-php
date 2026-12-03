<?php

namespace Albert\Tests\Security;

use Albert\App\Core\Http\Middleware\SecurityHeadersMiddleware;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Kernel;
use Albert\App\Core\View\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pen-test suite for the HTTP layer. Each test asserts the SECURE behaviour,
 * so a failing test is a finding. Requests go through the real Kernel wired
 * the same way as bootstrap.php, with the real application routes.
 */
#[Group('security')]
class HttpSecurityTest extends TestCase
{
    private Kernel $kernel;

    protected function setUp(): void
    {
        putenv('APP_DEBUG');

        $this->kernel = new Kernel();
        $this->kernel->container()->instance(
            View::class,
            new View(dirname(__DIR__, 2) . '/App/resources/views')
        );
        $this->kernel->pushMiddleware(new SecurityHeadersMiddleware());
        (require dirname(__DIR__, 2) . '/App/routes/web.php')($this->kernel->router());

        $this->kernel->router()->get('/boom', function (): never {
            throw new RuntimeException('SECRET-DB-PASSWORD=hunter2 in /var/www/html/Core/Kernel.php');
        });
        $this->kernel->router()->delete('/admin/wipe', fn () => 'WIPED');
    }

    protected function tearDown(): void
    {
        putenv('APP_DEBUG');
    }

    private function send(Request $request): Response
    {
        return $this->kernel->handle($request);
    }

    /** @return array<string, array{string}> */
    public static function xssPayloads(): array
    {
        return [
            'raw script tag'       => ['/hello/<script>alert(1)</script>'],
            'img onerror'          => ['/hello/<img src=x onerror=alert(1)>'],
            'svg onload'           => ['/hello/<svg onload=alert(1)>'],
            'percent-encoded tag'  => ['/hello/%3Cscript%3Ealert(1)%3C%2Fscript%3E'],
        ];
    }

    #[DataProvider('xssPayloads')]
    public function test_route_parameters_are_not_reflected_unescaped(string $uri): void
    {
        $response = $this->send(Request::create($uri));
        $body = (string) $response->getContent();

        $this->assertStringNotContainsStringIgnoringCase('<script', $body, 'Reflected XSS: <script> echoed');
        $this->assertStringNotContainsStringIgnoringCase('<img', $body, 'Reflected XSS: <img> echoed');
        $this->assertStringNotContainsStringIgnoringCase('<svg', $body, 'Reflected XSS: <svg> echoed');
    }

    public function test_route_parameters_are_url_decoded_before_reaching_controllers(): void
    {
        // Symfony's getPathInfo() is raw (not decoded). If the router never decodes,
        // controllers receive "%3Cscript%3E" today and authors will "fix" it by
        // decoding themselves, usually after any validation they did.
        $response = $this->send(Request::create('/hello/J%C3%BCrgen'));

        $this->assertSame('Hello, Jürgen!', $response->getContent());
    }

    public function test_exception_details_are_hidden_when_debug_is_off(): void
    {
        $response = $this->send(Request::create('/boom'));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('hunter2', (string) $response->getContent());
        $this->assertStringNotContainsString('/var/www', (string) $response->getContent());
    }

    public function test_debug_mode_cannot_be_enabled_by_a_request(): void
    {
        $request = Request::create('/boom', 'GET', ['APP_DEBUG' => 'true', 'debug' => '1']);
        $request->headers->set('X-Debug', 'true');

        $this->assertStringNotContainsString('hunter2', (string) $this->send($request)->getContent());
    }

    public function test_method_override_body_param_cannot_reach_destructive_routes(): void
    {
        $request = Request::create('/admin/wipe', 'POST', ['_method' => 'DELETE']);

        $this->assertNotSame('WIPED', $this->send($request)->getContent());
    }

    public function test_method_override_header_cannot_reach_destructive_routes(): void
    {
        // Symfony honours X-HTTP-Method-Override on every POST unless the framework
        // opts out, which lets a POST bypass method-based WAF / proxy / ACL rules.
        $request = Request::create('/admin/wipe', 'POST');
        $request->headers->set('X-HTTP-Method-Override', 'DELETE');

        $this->assertNotSame('WIPED', $this->send($request)->getContent());
    }

    public function test_get_cannot_reach_delete_route(): void
    {
        // The path exists for DELETE only, so GET gets 405 (with Allow) and never runs the action.
        $response = $this->send(Request::create('/admin/wipe', 'GET'));

        $this->assertSame(405, $response->getStatusCode());
        $this->assertNotSame('WIPED', $response->getContent());
    }

    public function test_path_tricks_do_not_bypass_route_matching(): void
    {
        foreach (['/admin//wipe', '/admin/./wipe', '/ADMIN/wipe', '/admin/wipe%00', '/admin/wipe/..'] as $uri) {
            $this->assertNotSame(
                'WIPED',
                $this->send(Request::create($uri, 'DELETE'))->getContent(),
                "Path normalisation trick reached the route: $uri"
            );
        }
    }

    public function test_static_route_segments_are_matched_literally(): void
    {
        // Route URIs are inserted into the regex unquoted, so "." in a route
        // matches any character and other metacharacters change the pattern.
        $this->kernel->router()->get('/download/report.pdf', fn () => 'REPORT');

        $this->assertSame(404, $this->send(Request::create('/download/reportXpdf'))->getStatusCode());
    }

    public function test_route_parameters_do_not_match_across_segments_or_newlines(): void
    {
        $this->assertSame(404, $this->send(Request::create('/hello/a/b'))->getStatusCode());

        try {
            $status = $this->send(Request::create("/hello/a\n"))->getStatusCode();
        } catch (\Symfony\Component\HttpFoundation\Exception\BadRequestException) {
            $status = 400; // rejected before routing: secure
        }
        $this->assertNotSame(200, $status);
    }

    public function test_framework_does_not_advertise_itself(): void
    {
        $response = $this->send(Request::create('/'));

        $this->assertFalse($response->headers->has('X-Powered-By'), 'X-Powered-By fingerprints the stack');
    }

    /** @return array<string, array{string}> */
    public static function securityHeaders(): array
    {
        return [
            'X-Content-Type-Options' => ['X-Content-Type-Options'],
            'X-Frame-Options or CSP frame-ancestors' => ['X-Frame-Options'],
            'Content-Security-Policy' => ['Content-Security-Policy'],
            'Referrer-Policy' => ['Referrer-Policy'],
        ];
    }

    #[DataProvider('securityHeaders')]
    public function test_baseline_security_headers_are_sent(string $header): void
    {
        $this->assertTrue(
            $this->send(Request::create('/'))->headers->has($header),
            "Missing security header: $header"
        );
    }

    public function test_responses_declare_a_charset(): void
    {
        $response = $this->send(Request::create('/hello/x'));
        $response->prepare(Request::create('/hello/x'));

        $this->assertStringContainsStringIgnoringCase('charset=', (string) $response->headers->get('Content-Type'));
    }

    public function test_twig_autoescapes_template_variables(): void
    {
        $view = new View(dirname(__DIR__, 2) . '/App/resources/views');
        $html = $view->render('welcome.twig', ['name' => '<script>alert(1)</script>']);

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_twig_cannot_render_templates_outside_the_views_directory(): void
    {
        $view = new View(dirname(__DIR__, 2) . '/App/resources/views');

        $this->expectException(\Twig\Error\LoaderError::class);
        $view->render('../../../.env');
    }
}
