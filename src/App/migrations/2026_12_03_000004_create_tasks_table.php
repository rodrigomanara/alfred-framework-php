<?php

use Albert\App\Core\Database\Migrations\Blueprint;
use Albert\App\Core\Database\Migrations\Migration;
use Albert\App\Core\Database\Migrations\Schema;

/** Example app: per-user task list (web UI at /tasks, token API at /api/tasks). */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id', 'users');
            $table->string('title', 200);
            $table->text('notes')->setNotnull(false);
            $table->boolean('done')->setDefault(false);
            $table->date('due_on')->setNotnull(false);
            $table->timestamps();
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('tasks');
    }
};
