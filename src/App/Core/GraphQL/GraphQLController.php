<?php

namespace Albert\App\Core\GraphQL;

use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\JsonResponse;
use Albert\App\Core\Http\Request;

/**
 * POST endpoint for GraphQL (GraphQL-over-HTTP, application/json). Register it in
 * App/routes/api.php, so ApiMiddleware enforces JSON bodies, CORS applies and the
 * response is no-store:
 *
 *     $router->post('/graphql', [GraphQLController::class, 'handle'], 'api.graphql');
 *
 * GET is intentionally not supported: it would let a cross-site <img>/<link> run
 * mutations-by-mistake and puts queries (and variables) in access logs.
 */
class GraphQLController
{
    public function __construct(private readonly GraphQLServer $server)
    {
    }

    public function handle(Request $request): JsonResponse
    {
        $body = $request->request->all();

        if (array_is_list($body) && $body !== []) {
            throw new HttpException(400, 'Batched GraphQL requests are not supported.');
        }

        $query = $body['query'] ?? null;
        $variables = $body['variables'] ?? null;
        $operationName = $body['operationName'] ?? null;

        if (!is_string($query) || trim($query) === '') {
            throw new HttpException(400, 'The "query" field is required and must be a string.');
        }

        if ($variables !== null && !is_array($variables)) {
            throw new HttpException(400, 'The "variables" field must be an object.');
        }

        if ($operationName !== null && !is_string($operationName)) {
            throw new HttpException(400, 'The "operationName" field must be a string.');
        }

        return new JsonResponse($this->server->execute($query, $variables, $operationName, $request));
    }
}
