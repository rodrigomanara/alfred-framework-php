<?php

namespace Albert\App\Core\View;

use Twig\Environment;
use Twig\Error\LoaderError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Loader\FilesystemLoader;

class View
{
    private Environment $twig;

    /**
     * @param string|string[] $viewsPath template roots, highest priority first: a
     *        template found in an earlier root hides the same name in later ones
     * @param array<string, string> $namespaces extra @name roots, e.g. ['app' => ...]
     *        so an override can {% extends '@app/page.twig' %}
     */
    public function __construct(string|array $viewsPath, bool $debug = false, array $namespaces = [])
    {
        $loader = new FilesystemLoader($viewsPath);
        foreach ($namespaces as $namespace => $path) {
            $loader->addPath($path, $namespace);
        }
        $this->twig = new Environment($loader, ['debug' => $debug]);
    }

    /**
     * @throws SyntaxError
     * @throws RuntimeError
     * @throws LoaderError
     */
    public function render(string $template, array $data = []): string
    {
        return $this->twig->render($template, $data);
    }

    /**
     * @return Environment
     */
    public function environment(): Environment
    {
        return $this->twig;
    }
}
