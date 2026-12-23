<?php

namespace Albert\Tests\Http;

use Albert\App\Models\Task;
use Albert\App\Core\Auth\AccessToken;
use Albert\App\Core\Auth\TokenRepository;
use Albert\Tests\Support\AppTestCase;
use DateTimeImmutable;

/** The example task app: JSON side (bearer tokens + abilities). */
class TokenApiTest extends AppTestCase
{
    private function issue(?array $abilities = null): string
    {
        $body = ['email' => 'alice@example.com', 'password' => 'correct horse', 'device_name' => 'phpunit'];
        if ($abilities !== null) {
            $body['abilities'] = $abilities;
        }
        $response = $this->api('POST', '/api/auth/token', $body);
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        return $this->json($response)['token'];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser();
    }

    public function test_issue_token_and_crud_tasks(): void
    {
        $token = $this->issue();
        $this->assertMatchesRegularExpression('/^alb_[a-f0-9]{64}$/', $token);

        $me = $this->json($this->api('GET', '/api/user', null, $token));
        $this->assertSame('alice@example.com', $me['data']['email']);
        $this->assertArrayNotHasKey('password', $me['data']);
        $this->assertSame(['tasks:read', 'tasks:write'], $me['token']['abilities']);

        $created = $this->api('POST', '/api/tasks', ['title' => 'From the API', 'due_on' => '2027-01-01'], $token);
        $this->assertSame(201, $created->getStatusCode());
        $task = $this->json($created)['data'];
        $this->assertSame('From the API', $task['title']);
        $this->assertFalse($task['done']);
        $this->assertSame('/api/tasks/' . $task['id'], $created->headers->get('Location'));

        $patched = $this->api('PATCH', '/api/tasks/' . $task['id'], ['done' => true], $token);
        $this->assertSame(200, $patched->getStatusCode());
        $this->assertTrue($this->json($patched)['data']['done']);
        $this->assertSame('From the API', $this->json($patched)['data']['title']);

        $this->assertSame(422, $this->api('PUT', '/api/tasks/' . $task['id'], ['done' => false], $token)->getStatusCode());

        $list = $this->json($this->api('GET', '/api/tasks?done=true', null, $token));
        $this->assertSame(1, $list['meta']['total']);

        $this->assertSame(204, $this->api('DELETE', '/api/tasks/' . $task['id'], null, $token)->getStatusCode());
        $this->assertSame(404, $this->api('GET', '/api/tasks/' . $task['id'], null, $token)->getStatusCode());
    }

    public function test_missing_and_invalid_tokens_get_401_with_challenge(): void
    {
        $missing = $this->api('GET', '/api/tasks');
        $this->assertSame(401, $missing->getStatusCode());
        $this->assertSame('Bearer realm="api"', $missing->headers->get('WWW-Authenticate'));

        $invalid = $this->api('GET', '/api/tasks', null, 'alb_' . str_repeat('0', 64));
        $this->assertSame(401, $invalid->getStatusCode());
        $this->assertStringContainsString('invalid_token', (string) $invalid->headers->get('WWW-Authenticate'));
    }

    public function test_read_only_token_cannot_write(): void
    {
        $token = $this->issue(['tasks:read']);

        $this->assertSame(200, $this->api('GET', '/api/tasks', null, $token)->getStatusCode());

        $denied = $this->api('POST', '/api/tasks', ['title' => 'nope'], $token);
        $this->assertSame(403, $denied->getStatusCode());
        $this->assertStringContainsString('insufficient_scope', (string) $denied->headers->get('WWW-Authenticate'));
        $this->assertSame(0, Task::count());
    }

    public function test_unknown_abilities_are_not_granted(): void
    {
        $token = $this->issue(['tasks:read', 'admin', '*']);

        $this->assertSame(['tasks:read'], $this->json($this->api('GET', '/api/user', null, $token))['token']['abilities']);
    }

    public function test_bad_credentials_are_401_and_throttled_with_429(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $response = $this->api('POST', '/api/auth/token', ['email' => 'alice@example.com', 'password' => 'x', 'device_name' => 'd']);
            $this->assertSame(401, $response->getStatusCode());
        }

        $locked = $this->api('POST', '/api/auth/token', ['email' => 'alice@example.com', 'password' => 'correct horse', 'device_name' => 'd']);
        $this->assertSame(429, $locked->getStatusCode());
        $this->assertGreaterThan(0, (int) $locked->headers->get('Retry-After'));
    }

    public function test_tasks_are_scoped_to_the_tokens_user(): void
    {
        $alice = $this->issue();
        $this->createUser('bob@example.com', 'bobs password', 'Bob');
        $bob = $this->json($this->api('POST', '/api/auth/token', ['email' => 'bob@example.com', 'password' => 'bobs password', 'device_name' => 'b']))['token'];

        $id = $this->json($this->api('POST', '/api/tasks', ['title' => 'Alice only'], $alice))['data']['id'];

        $this->assertSame(0, $this->json($this->api('GET', '/api/tasks', null, $bob))['meta']['total']);
        $this->assertSame(404, $this->api('GET', "/api/tasks/{$id}", null, $bob)->getStatusCode());
        $this->assertSame(404, $this->api('PATCH', "/api/tasks/{$id}", ['title' => 'pwned'], $bob)->getStatusCode());
        $this->assertSame(404, $this->api('DELETE', "/api/tasks/{$id}", null, $bob)->getStatusCode());
        $this->assertSame('Alice only', Task::find($id)->title);
    }

    public function test_revoking_the_current_token(): void
    {
        $token = $this->issue();

        $this->assertSame(204, $this->api('DELETE', '/api/auth/token', null, $token)->getStatusCode());
        $this->assertSame(401, $this->api('GET', '/api/user', null, $token)->getStatusCode());
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = \Albert\App\Models\User::find(1);
        $new = (new TokenRepository())->create($user, 'old', ['*'], new DateTimeImmutable('-1 minute'));

        $this->assertSame(401, $this->api('GET', '/api/user', null, $new['plainText'])->getStatusCode());
    }

    public function test_only_the_hash_is_stored(): void
    {
        $token = $this->issue();
        $stored = $this->connection->fetchOne('SELECT token FROM personal_access_tokens');

        $this->assertSame(hash('sha256', $token), $stored);
        $this->assertArrayNotHasKey('token', AccessToken::find(1)->toArray());
    }

    public function test_token_auth_does_not_leak_into_the_next_request(): void
    {
        $token = $this->issue();
        $this->assertSame(200, $this->api('GET', '/api/user', null, $token)->getStatusCode());

        $this->assertSame(401, $this->api('GET', '/api/user')->getStatusCode());
        $this->assertSame(302, $this->get('/tasks')->getStatusCode(), 'and not into session routes either');
    }
}
