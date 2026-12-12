<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Vaulter\Database\VaulterDatabase;

return new class extends Migration
{
    public function up(): void
    {
        $schema = app(VaulterDatabase::class)->connection()->getSchemaBuilder();
        $schema->create('office_assignments', static function (Blueprint $table): void {
            $table->string('review_key', 64)->primary();
            $table->string('reviewer')->nullable();
            $table->bigInteger('generation');
        });
        $schema->create('office_tasks', static function (Blueprint $table): void {
            $table->string('review_key', 64)->primary();
            $table->string('reviewer');
            $table->bigInteger('generation');
        });
        $schema->create('office_receipts', static function (Blueprint $table): void {
            $table->string('review_key', 64);
            $table->string('event_id', 64);
            $table->primary(['review_key', 'event_id']);
        });
        $schema->create('office_notices', static function (Blueprint $table): void {
            $table->string('review_key', 64);
            $table->bigInteger('generation');
            $table->string('reviewer');
            $table->timestamp('sent_at')->nullable();
            $table->primary(['review_key', 'generation']);
        });
    }

    public function down(): void
    {
        $db = app(VaulterDatabase::class)->connection();
        $tables = ['office_notices', 'office_receipts', 'office_tasks', 'office_assignments'];
        foreach ($tables as $table) {
            if ($db->table($table)->exists()) {
                throw new LogicException('Archive and reconcile the workflow before removing these tables.');
            }
        }
        foreach ($tables as $table) {
            $db->getSchemaBuilder()->drop($table);
        }
    }
};
