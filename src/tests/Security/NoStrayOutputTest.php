<?php

namespace Albert\Tests\Security;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * One stray byte before `<?php` (or after a closing `?>`) in any file the app loads is
 * sent before the response headers: every PHP response then goes out as a plain 200
 * with no security headers (CSP, X-Frame-Options, Retry-After on 429s...).
 */
#[Group('security')]
class NoStrayOutputTest extends TestCase
{
    public function test_no_php_file_emits_output_outside_php_tags(): void
    {
        $base = dirname(__DIR__, 2);
        $files = glob($base . '/{bootstrap*.php,public/*.php,bin/*.php,bin/console}', GLOB_BRACE) ?: [];
        foreach (['App', 'Custom'] as $dir) {
            if (!is_dir($base . '/' . $dir)) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base . '/' . $dir)) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }
        }

        $offenders = [];
        foreach ($files as $file) {
            $source = (string) file_get_contents($file);
            $source = str_starts_with($source, '#!') ? substr($source, strpos($source, "\n") + 1) : $source;
            if (!str_starts_with($source, '<?php') || preg_match('/\?>\s*$/', $source) === 1) {
                $offenders[] = substr($file, strlen($base) + 1);
            }
        }

        $this->assertNotEmpty($files);
        $this->assertSame([], $offenders, 'Output outside <?php ... in: ' . implode(', ', $offenders));
    }
}
