<?php

namespace Albert\App\Core\Http\Exception;

use Symfony\Component\HttpFoundation\Response;

/** 422 with per-field messages; rendered as {"error": {..., "errors": {field: [messages]}}}. */
class ValidationException extends HttpException
{
    /** @param array<string, string[]> $errors */
    public function __construct(private readonly array $errors, string $message = 'The given data was invalid.')
    {
        parent::__construct(Response::HTTP_UNPROCESSABLE_ENTITY, $message);
    }

    /** @return array<string, string[]> */
    public function errors(): array
    {
        return $this->errors;
    }
}
