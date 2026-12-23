<?php

namespace Albert\App\Core\Support;

/** Small naming helpers shared by the ORM (default table/key names) and the code generators. */
final class Str
{
    /** "BlogPost" / "blog-post" / "blog post" → "blog_post" */
    public static function snake(string $value): string
    {
        $value = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $value) ?? $value;
        $value = preg_replace('/[\s\-]+/', '_', $value) ?? $value;

        return strtolower($value);
    }

    /** "blog_post" / "blog-post" → "BlogPost" */
    public static function studly(string $value): string
    {
        return str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $value)));
    }

    /** "blog_post" → "blogPost" */
    public static function camel(string $value): string
    {
        return lcfirst(self::studly($value));
    }

    /** Naive English plural, good enough for table names: post→posts, category→categories, box→boxes. */
    public static function plural(string $value): string
    {
        if (preg_match('/[^aeiou]y$/i', $value)) {
            return substr($value, 0, -1) . 'ies';
        }

        if (preg_match('/(s|x|z|ch|sh)$/i', $value)) {
            return $value . 'es';
        }

        return $value . 's';
    }

    /** "App\Models\BlogPost" → "BlogPost" */
    public static function classBasename(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }
}
