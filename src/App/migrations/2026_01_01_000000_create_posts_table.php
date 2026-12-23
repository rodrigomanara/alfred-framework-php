<?php

use Albert\App\Core\Database\Migrations\Blueprint;
use Albert\App\Core\Database\Migrations\Migration;
use Albert\App\Core\Database\Migrations\Schema;

/** Table for the example Post model (REST: /api/posts, GraphQL: /api/graphql). */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        // Databases set up with the old `app:posts-table` command already have it.
        if ($schema->hasTable('posts')) {
            return;
        }

        $schema->create('posts', function (Blueprint $table): void {
            $table->id();
            $table->string('title', 200);
            $table->text('body')->setNotnull(false);
            $table->boolean('published')->setDefault(false);
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('posts');
    }
};
