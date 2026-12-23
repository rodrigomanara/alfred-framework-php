<?php

namespace Albert\Tests\Http;

use Albert\App\Models\User;
use Albert\App\Core\Auth\Hasher;
use Albert\Tests\Support\AppTestCase;

class AuthTest extends AppTestCase
{
    public function test_registration_logs_the_user_in(): void
    {
        $response = $this->post('/register', [
            'name' => 'Bob',
            'email' => ' Bob@Example.COM ',
            'password' => 'long enough',
            'password_confirmation' => 'long enough',
        ], '/register');

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/tasks', $response->headers->get('Location'));

        $user = User::query()->where('email', 'bob@example.com')->first();
        $this->assertNotNull($user, 'email is normalised to lower case');
        $this->assertTrue(Hasher::isHashed($user->password));
        $this->assertNotSame('long enough', $user->password);

        $page = $this->get('/tasks');
        $this->assertSame(200, $page->getStatusCode());
        $this->assertStringContainsString('Account created. Welcome, Bob!', (string) $page->getContent());
    }

    public function test_registration_validation_errors_redirect_back_with_old_input(): void
    {
        $response = $this->post('/register', [
            'name' => 'Bob',
            'email' => 'not-an-email',
            'password' => 'short',
            'password_confirmation' => 'different',
        ], '/register', ['HTTP_REFERER' => 'http://localhost/register']);

        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/register', $response->headers->get('Location'));

        $html = (string) $this->get('/register')->getContent();
        $this->assertStringContainsString('must be a valid email address', $html);
        $this->assertStringContainsString('value="not-an-email"', $html, 'old input is re-filled');
        $this->assertStringNotContainsString('value="short"', $html, 'passwords are never flashed back');

        // Flash data lasts one request only.
        $this->assertStringNotContainsString('must be a valid email address', (string) $this->get('/register')->getContent());
    }

    public function test_duplicate_email_is_rejected(): void
    {
        $this->createUser('taken@example.com');

        $this->post('/register', [
            'name' => 'X', 'email' => 'TAKEN@example.com', 'password' => 'long enough', 'password_confirmation' => 'long enough',
        ], '/register', ['HTTP_REFERER' => 'http://localhost/register']);

        $this->assertStringContainsString('already registered', (string) $this->get('/register')->getContent());
        $this->assertSame(1, User::count());
    }

    public function test_login_and_logout(): void
    {
        $this->createUser();

        $response = $this->login();
        $this->assertSame(303, $response->getStatusCode());
        $this->assertSame('/tasks', $response->headers->get('Location'));
        $this->assertStringContainsString('Welcome back, Alice!', (string) $this->get('/tasks')->getContent());

        $logout = $this->post('/logout', [], '/tasks');
        $this->assertSame(303, $logout->getStatusCode());
        $this->assertSame('/login', $logout->headers->get('Location'));

        $this->assertSame(302, $this->get('/tasks')->getStatusCode(), 'logged out: protected page redirects');
    }

    public function test_wrong_password_and_unknown_user_get_the_same_error(): void
    {
        $this->createUser();

        $this->post('/login', ['email' => 'alice@example.com', 'password' => 'nope'], '/login', ['HTTP_REFERER' => 'http://localhost/login']);
        $wrongPassword = (string) $this->get('/login')->getContent();

        $this->post('/login', ['email' => 'nobody@example.com', 'password' => 'nope'], '/login', ['HTTP_REFERER' => 'http://localhost/login']);
        $unknownUser = (string) $this->get('/login')->getContent();

        $this->assertStringContainsString('These credentials do not match our records.', $wrongPassword);
        $this->assertStringContainsString('These credentials do not match our records.', $unknownUser);
        $this->assertStringContainsString('value="alice@example.com"', $wrongPassword, 'email is re-filled');
    }

    public function test_guest_is_sent_to_login_and_back_to_the_intended_page(): void
    {
        $this->createUser();

        $response = $this->get('/account/tokens');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/login', $response->headers->get('Location'));

        $this->assertSame('/account/tokens', $this->login()->headers->get('Location'));
    }

    public function test_guest_pages_redirect_logged_in_users(): void
    {
        $this->createUser();
        $this->login();

        $this->assertSame('/tasks', $this->get('/login')->headers->get('Location'));
        $this->assertSame('/tasks', $this->get('/register')->headers->get('Location'));
    }

    public function test_json_clients_get_401_instead_of_a_redirect(): void
    {
        $response = $this->get('/tasks', ['HTTP_ACCEPT' => 'application/json']);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('Unauthenticated.', $this->json($response)['error']['message']);
    }

    public function test_login_is_throttled_after_repeated_failures(): void
    {
        $this->createUser();

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'alice@example.com', 'password' => 'wrong'], '/login', ['HTTP_REFERER' => 'http://localhost/login']);
        }

        // Even the right password is refused while locked.
        $response = $this->post('/login', ['email' => 'alice@example.com', 'password' => 'correct horse'], '/login', ['HTTP_REFERER' => 'http://localhost/login']);
        $this->assertSame('/login', $response->headers->get('Location'));
        $this->assertStringContainsString('Too many login attempts', (string) $this->get('/login')->getContent());

        // Another account from the same IP isn't affected.
        $this->createUser('bob@example.com', 'bobs password', 'Bob');
        $this->assertSame('/tasks', $this->login('bob@example.com', 'bobs password')->headers->get('Location'));
    }

    public function test_password_is_rehashed_when_the_cost_changes(): void
    {
        $user = $this->createUser();
        $this->assertStringStartsWith('$2y$10$', $user->password);

        putenv('BCRYPT_ROUNDS=11');
        $this->login();

        $this->assertStringStartsWith('$2y$11$', User::find($user->id)->password);
    }

    public function test_user_json_never_contains_the_password_hash(): void
    {
        $user = $this->createUser();

        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertStringNotContainsString('$2y$', json_encode($user));
    }

    public function test_is_admin_cannot_be_mass_assigned(): void
    {
        $this->post('/register', [
            'name' => 'Mallory', 'email' => 'm@example.com', 'is_admin' => '1',
            'password' => 'long enough', 'password_confirmation' => 'long enough',
        ], '/register');

        $this->assertFalse(User::query()->where('email', 'm@example.com')->first()->is_admin);
    }
}
