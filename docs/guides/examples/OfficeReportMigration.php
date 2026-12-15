<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Vaulter\Database\VaulterDatabase;

return new class extends Migration
{
    public function up(): void
    {
        app(VaulterDatabase::class)->connection()->getSchemaBuilder()->create('office_report_requests', static function (Blueprint $table): void {
            $table->string('approval', 64)->primary();
            $table->string('drive', 64);
            $table->string('request_id', 191);
            $table->unique(['drive', 'request_id']);
            $table->string('memo', 64);
            $table->string('revision', 64);
            $table->bigInteger('state_version');
            $table->bigInteger('generation');
            $table->bigInteger('ack_seq');
            $table->string('update_id', 36);
            $table->string('update_hash', 64);
            $table->bigInteger('covered_through');
            $table->string('digest', 64);
            $table->bigInteger('retain_until');
            $table->string('reviewer');
            $table->bigInteger('version');
            $table->string('state', 16);
            $table->string('event_hash', 64);
            $table->string('voter')->nullable();
            $table->string('publisher')->nullable();
            $table->string('release_id', 64)->nullable()->unique();
            $table->string('artifact_sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        $db = app(VaulterDatabase::class)->connection();
        if ($db->table('office_report_requests')->exists()) {
            throw new LogicException('Archive and reconcile the host decisions before rollback.');
        }
        $db->getSchemaBuilder()->drop('office_report_requests');
    }
};
