<?php

namespace Albert\Tests\Core;

use Albert\App\Models\Task;
use Albert\App\Models\User;
use Albert\App\Policies\TaskPolicy;
use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\Gate;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Session\ArraySessionStore;
use Albert\App\Core\Session\SessionManager;
use PHPUnit\Framework\TestCase;

class GateTest extends TestCase
{
    private AuthManager $auth;

    private Gate $gate;

    protected function setUp(): void
    {
        $this->auth = new AuthManager(new SessionManager(new ArraySessionStore()), User::class);
        $this->gate = new Gate($this->auth);
    }

    private function user(int $id, bool $admin = false): User
    {
        return User::newFromRow(['id' => $id, 'name' => 'u', 'email' => "u{$id}@x", 'password' => '', 'is_admin' => $admin ? 1 : 0]);
    }

    private function task(int $owner): Task
    {
        return Task::newFromRow(['id' => 1, 'user_id' => $owner, 'title' => 't', 'done' => 0]);
    }

    public function test_undefined_abilities_are_denied(): void
    {
        $this->auth->actingAs($this->user(1));

        $this->assertFalse($this->gate->allows('anything'));
    }

    public function test_guests_are_denied_unless_the_callback_accepts_null(): void
    {
        $this->gate->define('members', fn (User $user) => true);
        $this->gate->define('anyone', fn (?User $user) => true);

        $this->assertFalse($this->gate->allows('members'));
        $this->assertTrue($this->gate->allows('anyone'));
    }

    public function test_only_true_counts_as_allowed(): void
    {
        $this->auth->actingAs($this->user(1));
        $this->gate->define('truthy', fn (User $user) => 1);

        $this->assertFalse($this->gate->allows('truthy'));
    }

    public function test_policies(): void
    {
        $this->gate->policy(Task::class, TaskPolicy::class);
        $this->auth->actingAs($this->user(1));

        $this->assertTrue($this->gate->allows('update', $this->task(1)));
        $this->assertFalse($this->gate->allows('update', $this->task(2)));
        $this->assertTrue($this->gate->allows('create', Task::class));
        $this->assertFalse($this->gate->allows('owns', $this->task(1)), 'private policy methods are unreachable');
        $this->assertFalse($this->gate->allows('nonexistent', $this->task(1)));
    }

    public function test_before_hook_can_override(): void
    {
        $this->gate->policy(Task::class, TaskPolicy::class);
        $this->gate->before(fn (?User $user) => $user?->is_admin ? true : null);

        $this->auth->actingAs($this->user(9, admin: true));
        $this->assertTrue($this->gate->allows('delete', $this->task(1)));

        $this->auth->actingAs($this->user(2));
        $this->assertFalse($this->gate->allows('delete', $this->task(1)));
    }

    public function test_authorize_throws_403_for_users_and_401_for_guests(): void
    {
        $this->gate->define('nope', fn (User $user) => false);

        try {
            $this->gate->authorize('nope');
            $this->fail('expected exception');
        } catch (HttpException $e) {
            $this->assertSame(401, $e->getStatusCode());
        }

        $this->auth->actingAs($this->user(1));
        try {
            $this->gate->authorize('nope');
            $this->fail('expected exception');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }
}
