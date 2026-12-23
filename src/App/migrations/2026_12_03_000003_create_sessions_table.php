<?php

use Albert\App\Core\Database\Migrations\Blueprint;
use Albert\App\Core\Database\Migrations\Migration;
use Albert\App\Core\Database\Migrations\Schema;

/** Server-side sessions (Albert\App\Core\Session\DatabaseSessionStore). `id` is SHA-256 of the cookie value. */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('sessions', function (Blueprint $table): void {
            $table->string('id', 64);
            $table->setPrimaryKey(['id']);
            $table->text('payload');
            $table->integer('last_activity');
            $table->addIndex(['last_activity'], 'sessions_last_activity_index');
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('sessions');
    }
};
