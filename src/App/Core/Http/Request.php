<?php

namespace Albert\App\Core\Http;

use Albert\App\Core\Http\Exception\HttpException;
use Albert\App\Core\Session\Session;
use JsonException;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;

class Request extends SymfonyRequest
{
    /** Max nesting depth accepted when decoding a JSON body (guards against deep-nesting DoS). */
    public const JSON_MAX_DEPTH = 64;

    /** Whether the body is declared as JSON (application/json or any +json type). */
    public function isJson(): bool
    {
        $type = strtolower(trim(explode(';', (string) $this->headers->get('Content-Type', ''))[0]));

        return $type === 'application/json' || str_ends_with($type, '+json');
    }

    /**
     * Whether errors/responses for this request should be JSON: the route marked it
     * as an API request (ApiMiddleware sets the request format), or the client
     * prefers JSON in Accept, or it sent a JSON body.
     */
    public function wantsJson(): bool
    {
        if ($this->getRequestFormat(null) === 'json' || $this->isJson()) {
            return true;
        }

        foreach ($this->getAcceptableContentTypes() as $type) {
            if ($type === 'application/json' || str_ends_with($type, '+json')) {
                return true;
            }
            if ($type === 'text/html' || $type === '*/*') {
                return false;
            }
        }

        return false;
    }

    /**
     * Decodes the body as a JSON object/array. An empty body is []. Anything that
     * isn't valid JSON, or is a JSON scalar, is a 400.
     *
     * @return array<mixed>
     */
    public function json(): array
    {
        $content = $this->getContent();

        if (trim($content) === '') {
            return [];
        }

        try {
            $data = json_decode($content, true, self::JSON_MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw new HttpException(Response::HTTP_BAD_REQUEST, 'Malformed JSON body.');
        }

        if (!is_array($data)) {
            throw new HttpException(Response::HTTP_BAD_REQUEST, 'JSON body must be an object or an array.');
        }

        return $data;
    }

    /** Request attribute StartSession stores the session under. */
    public const SESSION_ATTRIBUTE = '_albert_session';

    /**
     * The server-side session (routes in the "web" group, i.e. behind StartSession).
     * Not Symfony's getSession(): that one is PHP-native-session based.
     */
    public function session(): Session
    {
        $session = $this->attributes->get(self::SESSION_ATTRIBUTE);

        if (!$session instanceof Session) {
            throw new \RuntimeException('No session on this request: add StartSession to the route.');
        }

        return $session;
    }

    public function hasAppSession(): bool
    {
        return $this->attributes->get(self::SESSION_ATTRIBUTE) instanceof Session;
    }
}
