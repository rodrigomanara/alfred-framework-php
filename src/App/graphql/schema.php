<?php

/**
 * GraphQL schema, served at POST /api/graphql (see App/routes/api.php).
 * Built code-first with webonyx/graphql-php: https://webonyx.github.io/graphql-php/
 *
 *     curl -X POST localhost:8080/api/graphql -H 'Content-Type: application/json' \
 *          -d '{"query":"{ posts(perPage: 5) { id title published } }"}'
 *
 * Resolvers can throw HttpException/ValidationException (or use findOrFail()):
 * their message is shown to the client; anything else is masked unless APP_DEBUG=true.
 */

use Albert\App\Models\Post;
use Albert\App\Core\Http\Validator;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use GraphQL\Type\Schema;

$postType = new ObjectType([
    'name' => 'Post',
    'fields' => [
        'id' => Type::nonNull(Type::id()),
        'title' => Type::nonNull(Type::string()),
        'body' => Type::string(),
        'published' => Type::nonNull(Type::boolean()),
    ],
]);

$postRules = [
    'title' => 'required|string|max:200',
    'body' => 'nullable|string|max:10000',
    'published' => 'sometimes|boolean',
];

return new Schema([
    'query' => new ObjectType([
        'name' => 'Query',
        'fields' => [
            'posts' => [
                'type' => Type::nonNull(Type::listOf(Type::nonNull($postType))),
                'args' => [
                    'page' => ['type' => Type::int(), 'defaultValue' => 1],
                    'perPage' => ['type' => Type::int(), 'defaultValue' => 15],
                ],
                'resolve' => fn ($root, array $args) => Post::paginate(min(100, $args['perPage']), $args['page'])['data'],
            ],
            'post' => [
                'type' => $postType,
                'args' => ['id' => Type::nonNull(Type::id())],
                'resolve' => fn ($root, array $args) => Post::find($args['id']),
            ],
        ],
    ]),
    'mutation' => new ObjectType([
        'name' => 'Mutation',
        'fields' => [
            'createPost' => [
                'type' => Type::nonNull($postType),
                'args' => [
                    'title' => Type::nonNull(Type::string()),
                    'body' => Type::string(),
                    'published' => Type::boolean(),
                ],
                'resolve' => fn ($root, array $args) => Post::create(Validator::validate($args, $postRules)),
            ],
            'updatePost' => [
                'type' => Type::nonNull($postType),
                'args' => [
                    'id' => Type::nonNull(Type::id()),
                    'title' => Type::string(),
                    'body' => Type::string(),
                    'published' => Type::boolean(),
                ],
                'resolve' => function ($root, array $args) use ($postRules) {
                    $post = Post::findOrFail($args['id']);
                    $partial = array_map(fn (string $rule) => 'sometimes|' . $rule, $postRules);

                    return $post->update(Validator::validate($args, $partial))->refresh();
                },
            ],
            'deletePost' => [
                'type' => Type::nonNull(Type::boolean()),
                'args' => ['id' => Type::nonNull(Type::id())],
                'resolve' => function ($root, array $args): bool {
                    Post::findOrFail($args['id'])->delete();

                    return true;
                },
            ],
        ],
    ]),
]);
