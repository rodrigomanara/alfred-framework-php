<?php

namespace Albert\Tests\Security;

use Albert\App\Core\Http\RedirectResponse;
use Albert\Tests\Support\AppTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pen-test suite for sessions, CSRF and authentication. Each test asserts the
 * SECURE behaviour, so a failing test is a finding.
 */
#[Group('security')]
class AuthSecurityTest extends AppTestCase
{
    public function test_session_cookie_flags(): void
    {
        $response = $this->get('/login');
        $cookie = $response->headers->getCookies()[0] ?? null;

        $this->assertNotNull($cookie, 'a page with a form starts a session');
        $this->assertSame('albert_session', $cookie->getName());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame(0, $cookie->getExpiresTime(), 'browser-session cookie');
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain(), 'host-only');
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function test_https_session_cookie_is_secure_with_host_prefix(): void
    {
        $response = $this->get('https://localhost/login');
        $cookie = $response->headers->getCookies()[0];

        $this->assertSame('__Host-albert_session', $cookie->getName());
        $this->assertTrue($cookie->isSecure());
    }

    public function test_stateless_pages_set_no_cookie(): void
    {
        $this->assertSame([], $this->get('/hello/world')->headers->getCookies());
        $this->assertSame([], $this->get('/demo')->headers->getCookies(), 'demo page renders no form for guests');
        $this->assertSame([], $this->api('GET', '/api/posts')->headers->getCookies());
    }

    public function test_session_fixation_planted_id_is_ignored(): void
    {
        $planted = str_repeat('ab', 32);
        $this->cookies['albert_session'] = $planted;

        $this->get('/login');

        $this->assertNotSame($planted, $this->sessionCookie());
    }

    public function test_session_id_rotates_on_login_and_old_id_is_dead(): void
    {
        $this->createUser();
        $this->get('/login');
        $before = $this->sessionCookie();

        $this->login();
        $after = $this->sessionCookie();
        $this->assertNotSame($before, $after);

        $this->cookies['albert_session'] = $before;
        $this->assertSame(302, $this->get('/tasks')->getStatusCode(), 'pre-login id grants nothing');
    }

    public function test_logged_out_session_cannot_be_replayed(): void
    {
        $this->createUser();
        $this->login();
        $stolen = $this->sessionCookie();

        $this->post('/logout', [], '/tasks');

        $this->cookies = ['albert_session' => $stolen];
        $this->assertSame(302, $this->get('/tasks')->getStatusCode());
    }

    public function test_session_ids_are_not_stored_in_plain_text(): void
    {
        $this->createUser();
        $this->login();

        $this->assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM sessions WHERE id = ?', [$this->sessionCookie()]));
        $this->assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM sessions WHERE id = ?', [hash('sha256', $this->sessionCookie())]));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function badCsrf(): array
    {
        return [
            'no token' => [[]],
            'empty token' => [['_token' => '']],
            'wrong token' => [['_token' => str_repeat('0', 64)]],
            'array token' => [['_token' => ['x']]],
        ];
    }

    #[DataProvider('badCsrf')]
    public function test_post_without_valid_csrf_token_is_419(array $form): void
    {
        $this->createUser();
        $this->get('/login');

        $response = $this->send('POST', '/login', $form + ['email' => 'alice@example.com', 'password' => 'correct horse']);

        $this->assertSame(419, $response->getStatusCode());
        $this->assertNotSame('/tasks', $response->headers->get('Location'));
    }

    public function test_csrf_token_from_another_session_is_rejected(): void
    {
        $this->createUser();
        $foreignToken = $this->csrfToken('/login');

        $this->cookies = [];
        $this->get('/login');
        $response = $this->send('POST', '/login', ['_token' => $foreignToken, 'email' => 'alice@example.com', 'password' => 'correct horse']);

        $this->assertSame(419, $response->getStatusCode());
    }

    public function test_csrf_header_is_accepted(): void
    {
        $this->createUser();
        $token = $this->csrfToken('/login');

        $response = $this->send('POST', '/login', ['email' => 'alice@example.com', 'password' => 'correct horse'], ['HTTP_X_CSRF_TOKEN' => $token]);

        $this->assertSame(303, $response->getStatusCode());
    }

    public function test_cross_origin_posts_are_blocked_even_with_a_token(): void
    {
        $this->createUser();
        $token = $this->csrfToken('/login');
        $form = ['_token' => $token, 'email' => 'alice@example.com', 'password' => 'correct horse'];

        $this->assertSame(403, $this->send('POST', '/login', $form, ['HTTP_ORIGIN' => 'https://evil.example'])->getStatusCode());
        $this->assertSame(403, $this->send('POST', '/login', $form, ['HTTP_ORIGIN' => 'null'])->getStatusCode());
        $this->assertSame(403, $this->send('POST', '/login', $form, ['HTTP_SEC_FETCH_SITE' => 'cross-site'])->getStatusCode());
        $this->assertSame(403, $this->send('POST', '/login', $form, ['HTTP_SEC_FETCH_SITE' => 'same-site'])->getStatusCode());
        $this->assertSame(303, $this->send('POST', '/login', $form, ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_SEC_FETCH_SITE' => 'same-origin'])->getStatusCode());
    }

    public function test_method_override_cannot_skip_csrf(): void
    {
        $this->createUser();
        $this->login();

        $response = $this->send('POST', '/logout', [], ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET']);

        $this->assertSame(419, $response->getStatusCode());
        $this->assertSame(200, $this->get('/tasks')->getStatusCode(), 'still logged in');
    }

    /** @return array<string, array{string}> */
    public static function offsiteTargets(): array
    {
        return [
            'absolute' => ['https://evil.example/x'],
            'protocol relative' => ['//evil.example/x'],
            'backslash' => ['/\\evil.example/x'],
            'javascript' => ['javascript:alert(1)'],
            'relative' => ['evil'],
            'crlf' => ["/x\r\nSet-Cookie: a=b"],
        ];
    }

    #[DataProvider('offsiteTargets')]
    public function test_safe_path_rejects_offsite_targets(string $target): void
    {
        $this->assertSame('/fallback', RedirectResponse::safePath($target, '/fallback'));
    }

    public function test_back_redirect_ignores_foreign_referer(): void
    {
        $response = $this->post('/login', ['email' => 'x@example.com', 'password' => 'bad'], '/login', ['HTTP_REFERER' => 'https://evil.example/phish']);

        $this->assertSame('/', $response->headers->get('Location'));
    }

    public function test_intended_url_cannot_point_offsite(): void
    {
        $this->createUser();
        // A protected URL whose request URI starts with "//" must not become an open redirect.
        $this->get('//evil.example/tasks');

        $location = (string) $this->login()->headers->get('Location');
        $this->assertStringStartsWith('/', $location);
        $this->assertStringStartsNotWith('//', $location);
    }

    public function test_bearer_token_in_query_string_is_ignored(): void
    {
        $this->createUser();
        $token = $this->json($this->api('POST', '/api/auth/token', ['email' => 'alice@example.com', 'password' => 'correct horse', 'device_name' => 'x']))['token'];

        $this->assertSame(401, $this->api('GET', '/api/tasks?access_token=' . $token . '&token=' . $token)->getStatusCode());
    }

    public function test_api_ignores_session_cookies(): void
    {
        $this->createUser();
        $this->login();

        $response = $this->kernel->handle(\Albert\App\Core\Http\Request::create('/api/user', 'GET', [], $this->cookies, [], ['HTTP_ACCEPT' => 'application/json']));

        $this->assertSame(401, $response->getStatusCode(), 'cookies never authenticate the API (no CSRF surface)');
    }

    public function test_api_token_issuance_does_not_reveal_whether_the_email_exists(): void
    {
        $this->createUser();

        $unknown = $this->api('POST', '/api/auth/token', ['email' => 'nobody@example.com', 'password' => 'x', 'device_name' => 'd']);
        $wrong = $this->api('POST', '/api/auth/token', ['email' => 'alice@example.com', 'password' => 'x', 'device_name' => 'd']);

        $this->assertSame($unknown->getStatusCode(), $wrong->getStatusCode());
        $this->assertSame($unknown->getContent(), $wrong->getContent());
    }

    public function test_token_page_and_new_token_are_not_cacheable(): void
    {
        $this->createUser();
        $this->login();

        $this->assertStringContainsString('no-store', (string) $this->get('/account/tokens')->headers->get('Cache-Control'));
    }

    public function test_plain_text_tokens_never_reach_the_session_store(): void
    {
        $this->createUser();
        $this->login();

        $html = (string) $this->post('/account/tokens', ['name' => 'x', 'abilities' => ['tasks:read']], '/account/tokens')->getContent();
        preg_match('/alb_[a-f0-9]{64}/', $html, $m);

        $payloads = implode("\n", $this->connection->fetchFirstColumn('SELECT payload FROM sessions'));
        $this->assertStringNotContainsString($m[0], $payloads);
    }

    public function test_overlong_passwords_are_rejected_not_truncated(): void
    {
        $long = str_repeat('a', 80);

        $this->post('/register', [
            'name' => 'L', 'email' => 'l@example.com', 'password' => $long, 'password_confirmation' => $long,
        ], '/register');

        $this->assertSame(0, \Albert\App\Models\User::count());
    }
}
