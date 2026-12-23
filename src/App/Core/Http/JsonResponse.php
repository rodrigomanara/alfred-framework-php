<?php

namespace Albert\App\Core\Http;

use JsonException;
use RuntimeException;

/**
 * A Response whose body is JSON-encoded data. Controllers may also just return an
 * array or a JsonSerializable (e.g. a Model): the Kernel wraps it in one of these.
 */
class JsonResponse extends Response
{
    public const ENCODING_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_PRESERVE_ZERO_FRACTION;

    /** @param array<string, string|string[]> $headers */
    final public function __construct(mixed $data = null, int $status = self::HTTP_OK, array $headers = [])
    {
        parent::__construct('', $status, $headers);

        $this->headers->set('Content-Type', 'application/json');

        // 204/304 must not carry a body.
        if ($status !== self::HTTP_NO_CONTENT && $status !== self::HTTP_NOT_MODIFIED) {
            $this->setData($data);
        }
    }

    public function setData(mixed $data): static
    {
        try {
            $this->setContent(json_encode($data, self::ENCODING_FLAGS));
        } catch (JsonException $exception) {
            throw new RuntimeException('Unable to encode JSON response: ' . $exception->getMessage(), 0, $exception);
        }

        return $this;
    }

    /** 201 Created, optionally with a Location header pointing at the new resource. */
    public static function created(mixed $data, ?string $location = null): static
    {
        return new static($data, self::HTTP_CREATED, $location === null ? [] : ['Location' => $location]);
    }

    public static function noContent(): static
    {
        return new static(null, self::HTTP_NO_CONTENT);
    }

    /**
     * Error body shape used for every API error: {"error": {"status": 404, "message": "..."}},
     * plus "errors" (field => messages) for validation failures.
     *
     * @param array<string, string[]> $errors
     * @param array<string, string|string[]> $headers
     */
    public static function error(int $status, string $message, array $errors = [], array $headers = []): static
    {
        $body = ['status' => $status, 'message' => $message];
        if ($errors !== []) {
            $body['errors'] = $errors;
        }

        return new static(['error' => $body], $status, $headers);
    }
}
