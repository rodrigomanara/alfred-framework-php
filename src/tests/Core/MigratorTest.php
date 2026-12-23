<?php

namespace Albert\Tests\Core;

use Albert\App\Core\Database\Migrations\Migrator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

class MigratorTest extends TestCase
{
    private Connection $db;

    private string $dir;

    protected function setUp(): void
    {
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->dir = sys_get_temp_dir() . '/albert-migrations-' . bin2hex(random_bytes(4));
        mkdir($this->dir);

        $this->migration('2026_01_01_000000_create_widgets_table', <<<'PHP'
            $schema->create('widgets', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 50);
                $table->boolean('active')->setDefault(true);
                $table->timestamps();
            });
        PHP, "\$schema->dropIfExists('widgets');");

        $this->migration('2026_01_02_000000_create_parts_table', <<<'PHP'
            $schema->create('parts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('widget_id', 'widgets');
                $table->decimal('price');
            });
        PHP, "\$schema->dropIfExists('parts');");

        file_put_contents($this->dir . '/README.md', 'ignored');
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function migration(string $name, string $up, string $down): void
    {
        file_put_contents($this->dir . "/$name.php", <<<PHP
        <?php
        use Albert\App\Core\Database\Migrations\Blueprint;
        use Albert\App\Core\Database\Migrations\Migration;
        use Albert\App\Core\Database\Migrations\Schema;

        return new class extends Migration {
            public function up(Schema \$schema): void
            {
        $up
            }

            public function down(Schema \$schema): void
            {
                $down
            }
        };
        PHP);
    }

    private function tables(): array
    {
        $tables = $this->db->createSchemaManager()->listTableNames();
        sort($tables);

        return $tables;
    }

    public function test_migrate_rollback_and_status(): void
    {
        $migrator = new Migrator($this->db, $this->dir);

        $this->assertSame(
            ['2026_01_01_000000_create_widgets_table', '2026_01_02_000000_create_parts_table'],
            $migrator->migrate()
        );
        $this->assertSame(['migrations', 'parts', 'widgets'], $this->tables());
        $this->assertSame([], $migrator->migrate(), 'second run is a no-op');

        $this->migration('2026_01_03_000000_add_color_to_widgets', <<<'PHP'
            $schema->table('widgets', function (Blueprint $table): void {
                $table->string('color', 20)->setNotnull(false);
            });
        PHP, "\$schema->table('widgets', fn (Blueprint \$table) => \$table->dropColumn('color'));");

        $this->assertSame(['2026_01_03_000000_add_color_to_widgets'], $migrator->pending());
        $migrator->migrate();
        $this->db->insert('widgets', ['name' => 'w', 'color' => 'red']);
        $this->assertSame('red', $this->db->fetchOne('SELECT color FROM widgets'));

        $status = $migrator->status();
        $this->assertSame([1, 1, 2], array_column($status, 'batch'));

        // Rollback undoes only the latest batch.
        $this->assertSame(['2026_01_03_000000_add_color_to_widgets'], $migrator->rollback());
        $this->assertFalse((new \Albert\App\Core\Database\Migrations\Schema($this->db))->hasColumn('widgets', 'color'));
        $this->assertSame('w', $this->db->fetchOne('SELECT name FROM widgets'), 'altering kept the data');

        $this->assertSame(
            ['2026_01_02_000000_create_parts_table', '2026_01_01_000000_create_widgets_table'],
            $migrator->rollback()
        );
        $this->assertSame(['migrations'], $this->tables());
        $this->assertSame([], $migrator->rollback());
    }

    public function test_failed_migration_is_not_recorded_and_is_rolled_back(): void
    {
        $this->migration('2026_01_03_000000_broken', <<<'PHP'
            $schema->create('half', fn (Blueprint $table) => $table->id());
            throw new \RuntimeException('boom');
        PHP, '');

        $migrator = new Migrator($this->db, $this->dir);

        try {
            $migrator->migrate();
            $this->fail('expected failure');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('2026_01_03_000000_broken', $e->getMessage());
            $this->assertStringContainsString('boom', $e->getMessage());
        }

        $this->assertSame(['2026_01_03_000000_broken'], $migrator->pending());
        $this->assertNotContains('half', $this->tables(), 'SQLite DDL is transactional: partial work undone');
    }

    public function test_shipped_app_migrations_run(): void
    {
        $migrator = new Migrator($this->db, __DIR__ . '/../../App/migrations');
        $migrator->migrate();

        $this->assertContains('posts', $this->tables());
        $migrator->rollback();
        $this->assertNotContains('posts', $this->tables());
    }
}
