<?php

namespace Albert\Tests\Http;

use Albert\App\Core\Http\Exception\ValidationException;
use Albert\App\Core\Http\Validator;
use PHPUnit\Framework\TestCase;

class ValidatorTest extends TestCase
{
    public function test_it_returns_only_validated_keys(): void
    {
        $data = Validator::validate(
            ['title' => 'Hi', 'id' => 99, 'is_admin' => true],
            ['title' => 'required|string', 'body' => 'nullable|string']
        );

        $this->assertSame(['title' => 'Hi'], $data);
    }

    public function test_it_collects_errors_per_field(): void
    {
        try {
            Validator::validate(
                ['title' => '', 'count' => '3', 'email' => 'nope', 'status' => 'x', 'name' => str_repeat('a', 6)],
                [
                    'title' => 'required|string',
                    'count' => 'integer',
                    'email' => 'email',
                    'status' => 'in:draft,live',
                    'name' => 'string|max:5',
                ]
            );
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
            $this->assertSame(['title', 'count', 'email', 'status', 'name'], array_keys($exception->errors()));
        }
    }

    public function test_sometimes_skips_missing_fields_and_nullable_accepts_null(): void
    {
        $data = Validator::validate(
            ['body' => null],
            ['title' => 'sometimes|required|string', 'body' => 'nullable|string']
        );

        $this->assertSame(['body' => null], $data);
    }

    public function test_null_is_rejected_without_nullable(): void
    {
        $this->expectException(ValidationException::class);

        Validator::validate(['flag' => null], ['flag' => 'boolean']);
    }
}
