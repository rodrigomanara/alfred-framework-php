<?php

namespace Albert\App\Http\Controllers;

use Albert\App\Models\Task;
use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\Gate;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\RedirectResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Validator;
use Albert\App\Core\View\View;

/**
 * Example app: a per-user task list with plain HTML forms. Routes (App/routes/web.php)
 * are in the "web" group (session + CSRF) behind Authenticate; every task is
 * loaded, then checked against App\Policies\TaskPolicy before it's shown or changed.
 * HTML forms only speak GET/POST, so update/toggle/delete are POSTs.
 */
class TaskController
{
    private const FILTERS = ['all', 'open', 'done'];

    public function __construct(
        private readonly View $view,
        private readonly AuthManager $auth,
        private readonly Gate $gate,
    ) {
    }

    /** GET /tasks?show=all|open|done */
    public function index(Request $request): Response
    {
        $filter = (string) $request->query->get('show', 'all');
        $filter = in_array($filter, self::FILTERS, true) ? $filter : 'all';

        $query = Task::query()->where('user_id', $this->auth->id());
        if ($filter !== 'all') {
            $query->where('done', $filter === 'done');
        }

        $tasks = $query->orderBy('done')->orderBy('id', 'desc')->get();
        $total = Task::query()->where('user_id', $this->auth->id())->count();
        $open = Task::query()->where('user_id', $this->auth->id())->where('done', false)->count();

        return new Response($this->view->render('tasks/index.twig', [
            'tasks' => $tasks,
            'filter' => $filter,
            'counts' => ['all' => $total, 'open' => $open, 'done' => $total - $open],
        ]));
    }

    /** POST /tasks */
    public function store(Request $request): Response
    {
        $this->gate->authorize('create', Task::class);

        $task = new Task($this->validated($request));
        $task->setAttribute('user_id', $this->auth->id());
        $task->save();

        $request->session()->flash('status', 'Task added.');

        return RedirectResponse::seeOther('/tasks');
    }

    /** GET /tasks/{id}/edit */
    public function edit(Request $request): Response
    {
        $task = $this->task($request, 'update');

        return new Response($this->view->render('tasks/edit.twig', ['task' => $task]));
    }

    /** POST /tasks/{id} */
    public function update(Request $request): Response
    {
        $task = $this->task($request, 'update');
        $data = $this->validated($request);
        $data['done'] = $request->request->get('done') === '1';
        $task->fill($data)->save();

        $request->session()->flash('status', 'Task updated.');

        return RedirectResponse::seeOther('/tasks');
    }

    /** POST /tasks/{id}/toggle */
    public function toggle(Request $request): Response
    {
        $task = $this->task($request, 'update');
        $task->fill(['done' => !$task->done])->save();

        return RedirectResponse::back($request, '/tasks');
    }

    /** POST /tasks/{id}/delete */
    public function destroy(Request $request): Response
    {
        $task = $this->task($request, 'delete');
        $task->delete();

        $request->session()->flash('status', 'Task deleted.');

        return RedirectResponse::seeOther('/tasks');
    }

    /**
     * Loads the task and checks the policy. Someone else's task is a 404, not a
     * 403, so ids can't be probed to learn which tasks exist.
     */
    private function task(Request $request, string $ability): Task
    {
        $id = (string) $request->attributes->get('id');
        $task = ctype_digit($id) ? Task::find((int) $id) : null;

        if ($task === null || $this->gate->denies($ability, $task)) {
            throw HttpException::notFound('Task not found.');
        }

        return $task;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        // Form fields arrive as strings; an empty optional field means "no value".
        $input = array_map(
            fn ($value) => is_string($value) && trim($value) === '' ? null : (is_string($value) ? trim($value) : $value),
            $request->request->all()
        );

        return Validator::validate($input, [
            'title' => 'required|string|max:200',
            'notes' => 'nullable|string|max:5000',
            'due_on' => 'nullable|date',
        ]);
    }
}
