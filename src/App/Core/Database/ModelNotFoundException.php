<?php

namespace Albert\App\Core\Database;

use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Support\Str;

/**
 * Thrown by findOrFail()/firstOrFail(). It's an HttpException, so an uncaught one
 * becomes a 404 ("Post not found.", JSON on API routes) without extra code.
 */
class ModelNotFoundException extends HttpException
{
    /** @param class-string<Model> $model */
    public function __construct(private readonly string $model)
    {
        parent::__construct(404, Str::classBasename($model) . ' not found.');
    }

    /** @return class-string<Model> */
    public function getModel(): string
    {
        return $this->model;
    }
}
