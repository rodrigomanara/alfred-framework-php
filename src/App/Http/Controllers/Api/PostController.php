<?php

namespace Albert\App\Http\Controllers\Api;

use Albert\App\Models\Post;
use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\JsonResponse;
use Albert\App\Core\Http\Request;
use Albert\App\Core\Http\Response;
use Albert\App\Core\Http\Validator;

/**
 * Example REST resource controller, registered in App/routes/api.php with
 * $router->resource('/posts', PostController::class) under the /api group.
 */
class PostController
{
    private const MAX_PER_PAGE = 100;

    /** GET /api/posts?page=1&per_page=15 */
    public function index(Request $request): JsonResponse
    {
        $page = $request->query->getInt('page', 1);
        $perPage = min(self::MAX_PER_PAGE, $request->query->getInt('per_page', 15));
        $result = Post::paginate($perPage, $page);

        return new JsonResponse([
            'data' => $result['data'],
            'meta' => [
                'page' => $result['page'],
                'per_page' => $result['per_page'],
                'total' => $result['total'],
                'last_page' => $result['last_page'],
            ],
        ]);
    }

    /** POST /api/posts */
    public function store(Request $request): JsonResponse
    {
        $data = Validator::validate($request->request->all(), [
            'title' => 'required|string|max:200',
            'body' => 'nullable|string|max:10000',
            'published' => 'sometimes|boolean',
        ]);

        $post = Post::create($data);

        return JsonResponse::created(['data' => $post], '/api/posts/' . $post->id);
    }

    /** GET /api/posts/{id} */
    public function show(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => $this->findOrFail($request)]);
    }

    /** PUT|PATCH /api/posts/{id} — PATCH may send any subset of fields; PUT must send all required ones. */
    public function update(Request $request): JsonResponse
    {
        $post = $this->findOrFail($request);
        $partial = $request->getRealMethod() === 'PATCH' ? 'sometimes|' : '';

        $data = Validator::validate($request->request->all(), [
            'title' => $partial . 'required|string|max:200',
            'body' => $partial . 'nullable|string|max:10000',
            'published' => 'sometimes|boolean',
        ]);

        $post->fill($data)->save();

        return new JsonResponse(['data' => Post::find($post->id)]);
    }

    /** DELETE /api/posts/{id} */
    public function destroy(Request $request): Response
    {
        $this->findOrFail($request)->delete();

        return JsonResponse::noContent();
    }

    private function findOrFail(Request $request): Post
    {
        $id = (string) $request->attributes->get('id');

        if (!ctype_digit($id) || ($post = Post::find((int) $id)) === null) {
            throw HttpException::notFound('Post not found.');
        }

        return $post;
    }
}
