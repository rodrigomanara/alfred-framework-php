<?php

namespace Albert\App\Core\Database\Migrations;

/**
 * A schema change. Migration files live in App/migrations/, are named
 * YYYY_MM_DD_HHMMSS_description.php, run in filename order, and return an
 * instance (usually an anonymous class):
 *
 *     return new class extends Migration {
 *         public function up(Schema $schema): void
 *         {
 *             $schema->create('posts', function (Blueprint $table) {
 *                 $table->id();
 *                 $table->string('title', 200);
 *                 $table->timestamps();
 *             });
 *         }
 *
 *         public function down(Schema $schema): void
 *         {
 *             $schema->dropIfExists('posts');
 *         }
 *     };
 */
abstract class Migration
{
    abstract public function up(Schema $schema): void;

    abstract public function down(Schema $schema): void;
}
