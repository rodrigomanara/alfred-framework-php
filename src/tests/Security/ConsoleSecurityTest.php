<?php

namespace Albert\Tests\Security;

use Albert\App\Core\Console\Commands\MakeControllerCommand;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;

/**
 * Pen-test suite for the scaffolding CLI. Lower severity (needs shell access or a
 * script that forwards untrusted names), but generators often end up wired into
 * admin panels or CI. Each test asserts the SECURE behaviour.
 */
#[Group('security')]
class ConsoleSecurityTest extends TestCase
{
    private string $sandbox;

    private string $controllers;

    protected function setUp(): void
    {
        $this->sandbox = sys_get_temp_dir() . '/albert-pentest-' . bin2hex(random_bytes(4));
        $this->controllers = $this->sandbox . '/app/Http/Controllers';
        mkdir($this->controllers, 0755, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->sandbox, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->sandbox);
    }

    private function make(string $name): void
    {
        try {
            (new CommandTester(new MakeControllerCommand($this->controllers)))->execute(['name' => $name]);
        } catch (Throwable) {
            // a rejection is the secure outcome
        }
    }

    public function test_controller_name_cannot_escape_controllers_directory(): void
    {
        $this->make('../../../public/shell');

        $this->assertFileDoesNotExist($this->sandbox . '/public/shell.php', 'Path traversal: file written outside app/');
    }

    public function test_controller_name_cannot_inject_php_code(): void
    {
        $this->make('Pwn { } system("id"); class X');

        $written = glob($this->controllers . '/*.php') ?: [];
        foreach ($written as $file) {
            $this->assertStringNotContainsString('system(', (string) file_get_contents($file), 'PHP code injected into stub');
        }
        $this->addToAssertionCount(1);
    }
}
