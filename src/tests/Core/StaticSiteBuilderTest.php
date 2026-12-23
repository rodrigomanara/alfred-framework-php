<?php

namespace Albert\Tests\Core;

use Albert\App\Core\View\StaticSiteBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class StaticSiteBuilderTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/albert-static-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/views/pages', 0777, true);
        mkdir($this->root . '/public', 0777, true);
        $this->view('layouts/base.twig', '<html><body>{% block content %}{% endblock %} url={{ page.url }}</body></html>');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    private function view(string $name, string $source): void
    {
        $path = $this->root . '/views/' . $name;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $source);
    }

    private function page(string $name, string $content = 'hi'): void
    {
        $this->view("pages/$name", "{% extends 'layouts/base.twig' %}{% block content %}$content{% endblock %}");
    }

    private function builder(): StaticSiteBuilder
    {
        $twig = new Environment(new FilesystemLoader($this->root . '/views'));

        return new StaticSiteBuilder($twig, $this->root . '/views', $this->root . '/public');
    }

    private function public(string $file): string
    {
        return (string) file_get_contents($this->root . '/public/' . $file);
    }

    /** @param array{pages: list<array<string, string>>} $result */
    private function statuses(array $result): array
    {
        return array_column($result['pages'], 'status', 'output');
    }

    public function test_pages_map_to_html_files_and_clean_urls(): void
    {
        $this->page('index.twig', 'home');
        $this->page('about.twig', 'about us');
        $this->page('docs/index.twig', 'docs');
        $this->page('docs/install.twig', 'install');
        $this->page('_partial.twig');
        $this->page('_drafts/secret.twig');

        $result = $this->builder()->build();

        $this->assertSame(
            ['/' => 'index.html', '/about' => 'about.html', '/docs/' => 'docs/index.html', '/docs/install' => 'docs/install.html'],
            array_column($result['pages'], 'output', 'url')
        );
        $this->assertStringContainsString('<body>about us url=/about</body>', $this->public('about.html'));
        $this->assertStringContainsString(StaticSiteBuilder::MARKER . ' from pages/about.twig', $this->public('about.html'));
        $this->assertFileDoesNotExist($this->root . '/public/_partial.html');
        $this->assertDirectoryDoesNotExist($this->root . '/public/_drafts');
    }

    public function test_rebuilding_unchanged_pages_leaves_files_untouched(): void
    {
        $this->page('about.twig');
        $this->builder()->build();
        touch($this->root . '/public/about.html', 1_000_000_000);

        $result = $this->builder()->build();

        $this->assertSame(['about.html' => 'unchanged'], $this->statuses($result));
        clearstatcache();
        $this->assertSame(1_000_000_000, filemtime($this->root . '/public/about.html'));
    }

    public function test_hand_written_files_are_never_overwritten_unless_forced(): void
    {
        $this->page('about.twig', 'generated');
        file_put_contents($this->root . '/public/about.html', 'hand written');

        $result = $this->builder()->build();
        $this->assertSame(['about.html' => 'conflict'], $this->statuses($result));
        $this->assertSame('hand written', $this->public('about.html'));

        $this->builder()->build(force: true);
        $this->assertStringContainsString('generated', $this->public('about.html'));
    }

    public function test_html_of_deleted_templates_is_removed_but_hand_written_html_is_kept(): void
    {
        $this->page('old/page.twig');
        $this->page('keep.twig');
        $this->builder()->build();
        file_put_contents($this->root . '/public/manual.html', 'mine');
        unlink($this->root . '/views/pages/old/page.twig');

        $result = $this->builder()->build();

        $this->assertSame(['old/page.html'], $result['removed']);
        $this->assertDirectoryDoesNotExist($this->root . '/public/old', 'emptied folder should be removed');
        $this->assertFileExists($this->root . '/public/keep.html');
        $this->assertSame('mine', $this->public('manual.html'));
    }

    public function test_undefined_variables_fail_the_page_instead_of_rendering_blank(): void
    {
        $this->page('broken.twig', '{{ titel }}');

        $result = $this->builder()->build();

        $this->assertSame(['broken.html' => 'error'], $this->statuses($result));
        $this->assertStringContainsString('titel', $result['pages'][0]['error']);
        $this->assertFileDoesNotExist($this->root . '/public/broken.html');
    }

    public function test_page_names_that_are_unsafe_in_a_url_are_rejected(): void
    {
        $this->page('my page.twig');

        $this->expectException(RuntimeException::class);
        $this->builder()->pages();
    }
}
