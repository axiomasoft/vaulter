<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Vaulter\Database\VaulterDatabase;

return new class extends Migration
{
    public function up(): void
    {
        app(VaulterDatabase::class)->connection()->getSchemaBuilder()->create('office_editions', static function (Blueprint $table): void {
            $table->string('id', 36)->primary();
            $table->string('drive', 64);
            $table->string('source', 64);
            $table->string('revision', 64);
            $table->string('source_document', 64)->index();
            $table->string('copy', 64)->nullable();
            $table->string('copy_document', 64)->nullable()->index();
            $table->string('copy_revision', 64)->nullable();
            $table->string('report_release', 64)->nullable();
            $table->string('attachment', 64)->nullable();
            $table->string('attachment_revision', 64)->nullable();
            $table->string('attachment_digest', 64)->nullable();
            $table->string('digest', 64);
            $table->string('intent', 64);
            $table->bigInteger('expires');
            $table->boolean('withdrawn')->default(false);
            $table->unique(['drive', 'source', 'revision']);
        });
    }

    public function down(): void
    {
        $db = app(VaulterDatabase::class)->connection();
        if ($db->table('office_editions')->exists()) {
            throw new LogicException('Archive and reconcile retained editions before removing this table.');
        }

        $db->getSchemaBuilder()->drop('office_editions');
    }
};
