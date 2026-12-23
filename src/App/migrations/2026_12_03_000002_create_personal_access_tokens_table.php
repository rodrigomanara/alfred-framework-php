<?php

use Albert\App\Core\Database\Migrations\Blueprint;
use Albert\App\Core\Database\Migrations\Migration;
use Albert\App\Core\Database\Migrations\Schema;

/** API bearer tokens (Albert\App\Core\Auth\AccessToken). `token` holds SHA-256 of the token, never the token. */
return new class extends Migration {
    public function up(Schema $schema): void
    {
        $schema->create('personal_access_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id', 'users');
            $table->string('name', 100);
            $table->string('token', 64);
            $table->text('abilities')->setNotnull(false);
            $table->dateTime('last_used_at')->setNotnull(false);
            $table->dateTime('expires_at')->setNotnull(false);
            $table->timestamps();
            $table->addUniqueIndex(['token'], 'personal_access_tokens_token_unique');
        });
    }

    public function down(Schema $schema): void
    {
        $schema->dropIfExists('personal_access_tokens');
    }
};
