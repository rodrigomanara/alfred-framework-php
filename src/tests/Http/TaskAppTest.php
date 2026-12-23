<?php

namespace Albert\Tests\Http;

use Albert\App\Models\Task;
use Albert\Tests\Support\AppTestCase;

/** The example task app: HTML side (session + CSRF + policy). */
class TaskAppTest extends AppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser();
        $this->login();
    }

    public function test_create_toggle_edit_and_delete_a_task(): void
    {
        $response = $this->post('/tasks', ['title' => 'Buy milk', 'notes' => '', 'due_on' => '2026-12-24'], '/tasks');
        $this->assertSame(303, $response->getStatusCode());

        $task = Task::query()->first();
        $this->assertSame('Buy milk', $task->title);
        $this->assertNull($task->notes, 'empty optional field stored as null');
        $this->assertSame(1, $task->user_id);

        $index = (string) $this->get('/tasks')->getContent();
        $this->assertStringContainsString('Buy milk', $index);
        $this->assertStringContainsString('due 2026-12-24', $index);

        $this->post("/tasks/{$task->id}/toggle", [], '/tasks');
        $this->assertTrue(Task::find($task->id)->done);

        $this->assertSame(200, $this->get("/tasks/{$task->id}/edit")->getStatusCode());
        $this->post("/tasks/{$task->id}", ['title' => 'Buy oat milk', 'notes' => 'two', 'due_on' => ''], '/tasks');
        $updated = Task::find($task->id);
        $this->assertSame('Buy oat milk', $updated->title);
        $this->assertFalse($updated->done, 'unchecked checkbox = not done');

        $this->post("/tasks/{$task->id}/delete", [], '/tasks');
        $this->assertNull(Task::find($task->id));
    }

    public function test_filters(): void
    {
        $this->post('/tasks', ['title' => 'Open one'], '/tasks');
        $this->post('/tasks', ['title' => 'Done one'], '/tasks');
        $done = Task::query()->where('title', 'Done one')->first();
        $this->post("/tasks/{$done->id}/toggle", [], '/tasks');

        $open = (string) $this->get('/tasks?show=open')->getContent();
        $this->assertStringContainsString('Open one', $open);
        $this->assertStringNotContainsString('Done one', $open);

        $this->assertStringContainsString('Open one', (string) $this->get('/tasks?show=bogus')->getContent());
    }

    public function test_users_cannot_see_or_touch_each_others_tasks(): void
    {
        $this->post('/tasks', ['title' => 'Alice secret'], '/tasks');
        $task = Task::query()->first();

        $this->post('/logout', [], '/tasks');
        $this->createUser('bob@example.com', 'bobs password', 'Bob');
        $this->login('bob@example.com', 'bobs password');

        $this->assertStringNotContainsString('Alice secret', (string) $this->get('/tasks')->getContent());
        $this->assertSame(404, $this->get("/tasks/{$task->id}/edit")->getStatusCode());
        $this->assertSame(404, $this->post("/tasks/{$task->id}", ['title' => 'pwned'], '/tasks')->getStatusCode());
        $this->assertSame(404, $this->post("/tasks/{$task->id}/toggle", [], '/tasks')->getStatusCode());
        $this->assertSame(404, $this->post("/tasks/{$task->id}/delete", [], '/tasks')->getStatusCode());

        $this->assertSame('Alice secret', Task::find($task->id)->title);
        $this->assertFalse(Task::find($task->id)->done);
    }

    public function test_user_id_cannot_be_injected(): void
    {
        $this->post('/tasks', ['title' => 'Mine', 'user_id' => '99'], '/tasks');

        $this->assertSame(1, Task::query()->first()->user_id);
    }

    public function test_validation_error_on_task_form(): void
    {
        $this->post('/tasks', ['title' => '', 'due_on' => 'not a date'], '/tasks', ['HTTP_REFERER' => 'http://localhost/tasks']);

        $html = (string) $this->get('/tasks')->getContent();
        $this->assertStringContainsString('The title field is required.', $html);
        $this->assertSame(0, Task::count());
    }

    public function test_api_token_page_shows_the_token_once(): void
    {
        $response = $this->post('/account/tokens', ['name' => 'laptop', 'abilities' => ['tasks:read'], 'expires_in_days' => '30'], '/account/tokens');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(1, preg_match('/(alb_[a-f0-9]{64})/', (string) $response->getContent(), $m));
        $token = $m[1];

        $this->assertSame(200, $this->api('GET', '/api/tasks', null, $token)->getStatusCode());
        $this->assertSame(403, $this->api('POST', '/api/tasks', ['title' => 'x'], $token)->getStatusCode(), 'read-only token');

        $page = (string) $this->get('/account/tokens')->getContent();
        $this->assertStringContainsString('laptop', $page);
        $this->assertStringNotContainsString($token, $page, 'never shown again');

        preg_match('#/account/tokens/(\d+)/revoke#', $page, $id);
        $this->post("/account/tokens/{$id[1]}/revoke", [], '/account/tokens');
        $this->assertSame(401, $this->api('GET', '/api/tasks', null, $token)->getStatusCode());
    }

    public function test_demo_page_renders(): void
    {
        $html = (string) $this->get('/demo')->getContent();

        $this->assertStringContainsString('Interactive demo', $html);
        $this->assertStringContainsString('/api/tasks', $html);
        $this->assertStringContainsString('<script src="/assets/demo.js" defer></script>', $html);
    }
}
