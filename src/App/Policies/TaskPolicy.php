<?php

namespace Albert\App\Policies;

use Albert\App\Models\Task;
use Albert\App\Models\User;

/**
 * Who may do what with a Task. Registered in bootstrap-low-level.php:
 * $gate->policy(Task::class, TaskPolicy::class). Used as $gate->authorize('update', $task)
 * in controllers and {% if can('update', task) %} in Twig.
 */
class TaskPolicy
{
    public function view(User $user, Task $task): bool
    {
        return $this->owns($user, $task);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, Task $task): bool
    {
        return $this->owns($user, $task);
    }

    public function delete(User $user, Task $task): bool
    {
        return $this->owns($user, $task);
    }

    /** (int): MySQL drivers may return ids as strings. */
    private function owns(User $user, Task $task): bool
    {
        return (int) $task->user_id === (int) $user->id;
    }
}
