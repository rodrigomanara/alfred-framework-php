<?php

namespace Albert\Tests\Core;

use Albert\App\Core\Database\Connection;
use PHPUnit\Framework\TestCase;

class SqlitePragmasTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/albert-pragmas-' . bin2hex(random_bytes(4));
        putenv('DB_CONNECTION=sqlite');
        putenv("DB_DATABASE={$this->dir}/test.sqlite");
    }

    protected function tearDown(): void
    {
        putenv('DB_CONNECTION');
        putenv('DB_DATABASE');
        array_map('unlink', glob($this->dir . '/*') ?: []);
        @rmdir($this->dir);
    }

    public function test_sqlite_connections_use_wal_with_a_bounded_busy_timeout(): void
    {
        $connection = Connection::fromEnv($this->dir);

        $this->assertSame('wal', strtolower((string) $connection->fetchOne('PRAGMA journal_mode')));
        $this->assertSame(1, (int) $connection->fetchOne('PRAGMA synchronous'), 'expected synchronous=NORMAL (1)');
        $this->assertSame(5000, (int) $connection->fetchOne('PRAGMA busy_timeout'));
    }
}
