<?php

namespace Albert\App\Core\Http;

use Albert\App\Core\Http\Exception\ValidationException;
use InvalidArgumentException;

/**
 * Minimal input validator for API payloads.
 *
 *   $data = Validator::validate($request->json(), [
 *       'title' => 'required|string|max:200',
 *       'body' => 'sometimes|nullable|string',
 *   ]);
 *
 * Returns ONLY the keys that have rules (unknown input is dropped), or throws a
 * ValidationException (422). Rules:
 *   required   key must be present and not null/""      sometimes  only validate if present
 *   nullable   null is accepted                          string, integer, numeric, boolean, array, email
 *   min:n / max:n   string length, number value, or array size     in:a,b,c   value must be one of the list
 *   confirmed  "<field>_confirmation" must hold the identical value (password forms)
 */
final class Validator
{
    /**
     * @param array<mixed> $data
     * @param array<string, string|string[]> $rules
     * @return array<string, mixed>
     */
    public static function validate(array $data, array $rules): array
    {
        $errors = [];
        $validated = [];

        foreach ($rules as $field => $fieldRules) {
            $fieldRules = is_array($fieldRules) ? $fieldRules : explode('|', $fieldRules);
            $present = array_key_exists($field, $data);
            $value = $data[$field] ?? null;

            if (!$present && in_array('sometimes', $fieldRules, true)) {
                continue;
            }

            if (in_array('required', $fieldRules, true) && ($value === null || $value === '' || $value === [])) {
                $errors[$field][] = "The {$field} field is required.";
                continue;
            }

            if (!$present) {
                continue;
            }

            if ($value === null) {
                if (in_array('nullable', $fieldRules, true)) {
                    $validated[$field] = null;
                } else {
                    $errors[$field][] = "The {$field} field may not be null.";
                }
                continue;
            }

            foreach ($fieldRules as $rule) {
                $message = $rule === 'confirmed'
                    ? (($data[$field . '_confirmation'] ?? null) === $value ? null : "The {$field} confirmation does not match.")
                    : self::check($field, $value, $rule);
                if ($message !== null) {
                    $errors[$field][] = $message;
                }
            }

            if (!isset($errors[$field])) {
                $validated[$field] = $value;
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $validated;
    }

    private static function check(string $field, mixed $value, string $rule): ?string
    {
        [$name, $argument] = array_pad(explode(':', $rule, 2), 2, null);

        return match ($name) {
            'required', 'sometimes', 'nullable' => null,
            'string' => is_string($value) ? null : "The {$field} field must be a string.",
            'integer' => is_int($value) ? null : "The {$field} field must be an integer.",
            'numeric' => is_int($value) || is_float($value) ? null : "The {$field} field must be a number.",
            'boolean' => is_bool($value) ? null : "The {$field} field must be true or false.",
            'array' => is_array($value) ? null : "The {$field} field must be an array.",
            'email' => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false
                ? null : "The {$field} field must be a valid email address.",
            'min' => self::size($value) >= (float) $argument
                ? null : "The {$field} field must be at least {$argument}.",
            'max' => self::size($value) <= (float) $argument
                ? null : "The {$field} field may not be greater than {$argument}.",
            'date' => self::isDate($value) ? null : "The {$field} field must be a valid date.",
            'in' => in_array($value, explode(',', (string) $argument), true)
                ? null : "The selected {$field} is invalid.",
            default => throw new InvalidArgumentException("Unknown validation rule [{$name}]."),
        };
    }

    private static function isDate(mixed $value): bool
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > 64) {
            return false;
        }

        try {
            new \DateTimeImmutable($value);

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    private static function size(mixed $value): float
    {
        return match (true) {
            is_string($value) => (float) mb_strlen($value),
            is_array($value) => (float) count($value),
            is_int($value), is_float($value) => (float) $value,
            default => 0.0,
        };
    }
}
