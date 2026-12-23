<?php

namespace Albert\App\Core\GraphQL;

use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Http\Exception\ValidationException;
use GraphQL\Error\DebugFlag;
use GraphQL\Error\FormattedError;
use GraphQL\GraphQL;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use GraphQL\Validator\Rules\DisableIntrospection;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQL\Validator\Rules\QueryDepth;

/**
 * Executes GraphQL operations against a webonyx/graphql-php Schema with
 * production-safe defaults:
 *
 *  - query depth and complexity limits (stops deeply nested / huge queries);
 *  - introspection only when $debug (APP_DEBUG) is on;
 *  - internal error messages masked unless $debug. Errors thrown from resolvers
 *    as an HttpException with a 4xx status (incl. ValidationException and
 *    ModelNotFoundException) are client-facing, so their message is kept and the
 *    status/field errors go in `extensions`.
 */
class GraphQLServer
{
    public function __construct(
        private readonly Schema $schema,
        private readonly bool $debug = false,
        private readonly int $maxDepth = 10,
        private readonly int $maxComplexity = 500,
    ) {
    }

    /**
     * @param array<string, mixed>|null $variables
     * @return array<string, mixed> the response body ({data, errors})
     */
    public function execute(string $query, ?array $variables = null, ?string $operationName = null, mixed $context = null): array
    {
        $rules = [
            ...DocumentValidator::defaultRules(),
            new QueryDepth($this->maxDepth),
            new QueryComplexity($this->maxComplexity),
        ];

        if (!$this->debug) {
            $rules[] = new DisableIntrospection(DisableIntrospection::ENABLED);
        }

        $result = GraphQL::executeQuery($this->schema, $query, null, $context, $variables, $operationName, null, $rules);
        $result->setErrorFormatter(fn (\Throwable $error) => $this->formatError($error));

        return $result->toArray($this->debug ? DebugFlag::INCLUDE_DEBUG_MESSAGE : DebugFlag::NONE);
    }

    public function schema(): Schema
    {
        return $this->schema;
    }

    /**
     * @return array{message: string, locations?: array<int, array{line: int, column: int}>,
     *     path?: array<int, int|string>, extensions?: array<string, mixed>}
     */
    private function formatError(\Throwable $error): array
    {
        $formatted = FormattedError::createFromException(
            $error,
            $this->debug ? DebugFlag::INCLUDE_DEBUG_MESSAGE : DebugFlag::NONE
        );
        $previous = $error->getPrevious();

        if ($previous instanceof HttpException && $previous->getStatusCode() < 500) {
            $formatted['message'] = $previous->getMessage();
            $formatted['extensions']['status'] = $previous->getStatusCode();

            if ($previous instanceof ValidationException) {
                $formatted['extensions']['errors'] = $previous->errors();
            }
        }

        return $formatted;
    }
}
