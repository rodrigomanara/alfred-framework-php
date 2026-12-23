<?php

namespace Albert\App\Core\Console\Scaffold;

use InvalidArgumentException;

/**
 * One column from a generator's --fields option: "title:string", "body:text?" (nullable).
 * Names and types are whitelisted, because both end up in generated PHP and SQL.
 */
final class Field
{
    /** type => [Blueprint method, model cast or null, validation rule] */
    public const TYPES = [
        'string' => ['string', null, 'string|max:255'],
        'text' => ['text', null, 'string|max:65535'],
        'integer' => ['integer', 'int', 'integer'],
        'bigint' => ['bigInteger', 'int', 'integer'],
        'boolean' => ['boolean', 'bool', 'boolean'],
        'float' => ['float', 'float', 'numeric'],
        'decimal' => ['decimal', 'float', 'numeric'],
        'date' => ['date', null, 'date'],
        'datetime' => ['dateTime', 'datetime', 'date'],
        'json' => ['json', 'json', 'array'],
    ];

    private const RESERVED = ['id', 'created_at', 'updated_at'];

    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly bool $nullable,
    ) {
    }

    /**
     * Parses "title:string,body:text?,published:boolean". A field without a type is a string.
     *
     * @return list<Field>
     */
    public static function parseList(string $spec): array
    {
        $fields = [];

        foreach (array_filter(array_map('trim', explode(',', $spec)), fn ($part) => $part !== '') as $part) {
            [$name, $type] = array_pad(explode(':', $part, 2), 2, 'string');
            $nullable = str_ends_with($type, '?');
            $type = strtolower(rtrim($type, '?'));

            if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name)) {
                throw new InvalidArgumentException("Invalid field name [$name]: use snake_case letters, digits and _.");
            }

            if (in_array($name, self::RESERVED, true)) {
                throw new InvalidArgumentException("Field [$name] is generated automatically; leave it out.");
            }

            if (!isset(self::TYPES[$type])) {
                throw new InvalidArgumentException(
                    "Unknown field type [$type] for [$name]. Use one of: " . implode(', ', array_keys(self::TYPES)) . '.'
                );
            }

            if (isset($fields[$name])) {
                throw new InvalidArgumentException("Field [$name] is listed twice.");
            }

            $fields[$name] = new self($name, $type, $nullable);
        }

        return array_values($fields);
    }

    public function blueprintMethod(): string
    {
        return self::TYPES[$this->type][0];
    }

    public function cast(): ?string
    {
        return self::TYPES[$this->type][1];
    }

    /** Validator rules for create (or, with $partial, for PATCH). */
    public function rules(bool $partial = false): string
    {
        $presence = match (true) {
            $this->nullable => 'nullable',
            // NOT NULL DEFAULT false in the migration, so it may be omitted.
            $this->type === 'boolean' => 'sometimes',
            default => 'required',
        };

        return ($partial && $presence !== 'sometimes' ? 'sometimes|' : '') . $presence . '|' . self::TYPES[$this->type][2];
    }

    /** Long/structured values are left out of index tables. */
    public function listable(): bool
    {
        return !in_array($this->type, ['text', 'json'], true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->name));
    }
}
