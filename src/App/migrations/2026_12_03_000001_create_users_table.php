<?php

use Albert\App\Core\Database\Migrations\Blueprint;
use Albert\App\Core\Database\Migrations\Migration;
use Albert\App\Core\Database\Migrations\Schema;

/** Accounts for the session/token auth (App\Models\User). Emails are stored lower-cased. */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('email', 254);
            $table->string('password', 255);
            $table->boolean('is_admin')->setDefault(false);
            $table->timestamps();
            $table->addUniqueIndex(['email'], 'users_email_unique');
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('users');
    }
};
