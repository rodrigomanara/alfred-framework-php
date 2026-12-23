<?php

namespace Albert\App\Core\Http\Exception;

use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Throw from a controller/middleware to end the request with a given status.
 * The message is client-facing (it's rendered even when APP_DEBUG is off), so
 * never put internal details in it.
 */
class HttpException extends RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        private readonly int $statusCode,
        string $message = '',
        private readonly array $headers = [],
        ?Throwable $previous = null,
    ) {
        $message = $message !== '' ? $message : (Response::$statusTexts[$statusCode] ?? 'Error');

        parent::__construct($message, 0, $previous);
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /** @return array<string, string> */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public static function notFound(string $message = 'Not Found'): self
    {
        return new self(Response::HTTP_NOT_FOUND, $message);
    }
}
