<?php

namespace Albert\App\Http\Controllers\Api;

use Albert\App\Models\Task;
use Albert\App\Core\Auth\AuthManager;
use Albert\App\Core\Auth\Gate;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\JsonResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Validator;

/**
 * Example app, JSON side: /api/tasks, authenticated with a bearer token
 * (AuthenticateWithToken) and scoped by token abilities: tasks:read for
 * index/show, tasks:write for store/update/destroy (see App/routes/api.php).
 * A user only ever sees their own tasks (TaskPolicy).
 */
class TaskController
{
    private const MAX_PER_PAGE = 100;

    private const RULES = [
        'title' => 'required|string|max:200',
        'notes' => 'nullable|string|max:5000',
        'done' => 'sometimes|boolean',
        'due_on' => 'nullable|date',
    ];

    public function __construct(private readonly AuthManager $auth, private readonly Gate $gate)
    {
    }

    /** GET /api/tasks?page=1&per_page=15&done=true|false */
    public function index(Request $request): JsonResponse
    {
        $query = Task::query()->where('user_id', $this->auth->id());

        $done = $request->query->get('done');
        if ($done === 'true' || $done === 'false') {
            $query->where('done', $done === 'true');
        }

        $result = $query->orderBy('id', 'desc')->paginate(
            max(1, min(self::MAX_PER_PAGE, $request->query->getInt('per_page', 15))),
            max(1, $request->query->getInt('page', 1))
        );

        return new JsonResponse([
            'data' => $result['data'],
            'meta' => array_diff_key($result, ['data' => true]),
        ]);
    }

    /** POST /api/tasks */
    public function store(Request $request): JsonResponse
    {
        $this->gate->authorize('create', Task::class);

        $task = new Task(Validator::validate($request->request->all(), self::RULES));
        $task->setAttribute('user_id', $this->auth->id());
        $task->save();

        return JsonResponse::created(['data' => Task::find($task->id)], '/api/tasks/' . $task->id);
    }

    /** GET /api/tasks/{id} */
    public function show(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => $this->task($request, 'view')]);
    }

    /** PUT|PATCH /api/tasks/{id} */
    public function update(Request $request): JsonResponse
    {
        $task = $this->task($request, 'update');
        $rules = self::RULES;

        if ($request->getRealMethod() === 'PATCH') {
            $rules = array_map(fn (string $rule) => str_starts_with($rule, 'sometimes|') ? $rule : 'sometimes|' . $rule, $rules);
        }

        $task->fill(Validator::validate($request->request->all(), $rules))->save();

        return new JsonResponse(['data' => Task::find($task->id)]);
    }

    /** DELETE /api/tasks/{id} */
    public function destroy(Request $request): Response
    {
        $this->task($request, 'delete')->delete();

        return JsonResponse::noContent();
    }

    /** Someone else's task is a 404 (not 403): ids can't be probed. */
    private function task(Request $request, string $ability): Task
    {
        $id = (string) $request->attributes->get('id');
        $task = ctype_digit($id) ? Task::find((int) $id) : null;

        if ($task === null || $this->gate->denies($ability, $task)) {
            throw HttpException::notFound('Task not found.');
        }

        return $task;
    }
}
