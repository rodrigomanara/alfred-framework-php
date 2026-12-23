<?php

namespace Albert\App\Core\Support;

use LogicException;

/**
 * Lets an application override the shipped App/ code from a separate folder
 * (src/Custom/, namespace Albert\Custom\) without editing App/ itself, so App/
 * can be updated without merge conflicts.
 *
 * Anything in Custom/ that mirrors a path in App/ wins:
 *
 *   Custom/Http/Controllers/TaskController.php   class Albert\Custom\Http\Controllers\TaskController
 *                                                extends \Albert\App\Http\Controllers\TaskController
 *   Custom/resources/views/tasks/index.twig      (may {% extends '@app/tasks/index.twig' %})
 *   Custom/routes/web.php, Custom/routes/api.php (loaded first: first matching route wins)
 *   Custom/migrations/<same file name>.php
 *   Custom/graphql/schema.php
 *   Custom/Commands/*.php                         (same command name replaces App's; a subclass
 *                                                must repeat #[AsCommand] — attributes aren't inherited)
 *
 * Class overrides must extend the App class they replace, so every type hint
 * on the original keeps working. They apply wherever the framework creates the
 * class by name (container: controllers, middleware, commands; the user model
 * and policies in the bootstrap). A static call written in code, e.g.
 * Task::find(), always means the class it names.
 */
final class AppOverrides
{
    public const APP_NAMESPACE = 'Albert\\App\\';
    public const CUSTOM_NAMESPACE = 'Albert\\Custom\\';

    /** @var array<string, string> resolved class cache */
    private array $classes = [];

    public function __construct(
        private readonly string $appPath,
        private readonly string $customPath,
    ) {
    }

    public function appPath(string $relative = ''): string
    {
        return self::join($this->appPath, $relative);
    }

    public function customPath(string $relative = ''): string
    {
        return self::join($this->customPath, $relative);
    }

    /**
     * The class to instantiate for $class: its Albert\Custom\ counterpart when
     * one exists, else $class itself. Non-App classes are returned unchanged.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return class-string<T>
     */
    public function classFor(string $class): string
    {
        if (isset($this->classes[$class])) {
            /** @var class-string<T> */
            return $this->classes[$class];
        }

        $resolved = $class;
        $name = ltrim($class, '\\');

        if (str_starts_with($name, self::APP_NAMESPACE)) {
            $custom = self::CUSTOM_NAMESPACE . substr($name, strlen(self::APP_NAMESPACE));

            // class_exists() autoloads, i.e. one file check for a class that isn't overridden.
            if (class_exists($custom)) {
                if (!is_a($custom, $class, true)) {
                    throw new LogicException("Override [$custom] must extend [$class].");
                }
                $resolved = $custom;
            }
        }

        /** @var class-string<T> */
        return $this->classes[$class] = $resolved;
    }

    /** Custom/$relative if that file exists, else App/$relative. */
    public function file(string $relative): string
    {
        $custom = $this->customPath($relative);

        return is_file($custom) ? $custom : $this->appPath($relative);
    }

    /**
     * Existing directories for $relative, highest priority first (Custom, then App).
     *
     * @return list<string>
     */
    public function directories(string $relative): array
    {
        return array_values(array_filter(
            [$this->customPath($relative), $this->appPath($relative)],
            'is_dir'
        ));
    }

    /**
     * Existing files for $relative, highest priority first: for things that are
     * layered rather than replaced (route files).
     *
     * @return list<string>
     */
    public function files(string $relative): array
    {
        return array_values(array_filter(
            [$this->customPath($relative), $this->appPath($relative)],
            'is_file'
        ));
    }

    private static function join(string $base, string $relative): string
    {
        return $relative === '' ? rtrim($base, '/') : rtrim($base, '/') . '/' . ltrim($relative, '/');
    }
}
