<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Schema\Blueprint;
use Vaulter\Configuration\DatabaseOptions;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        $container = Container::getInstance();
        $connection = $container->make(VaulterDatabase::class)->connection();
        $table = $container->make(DatabaseOptions::class)->table('derivative_intents');
        $schema = $connection->getSchemaBuilder();

        if ($schema->hasTable($table)) {
            return;
        }

        $schema->create($table, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('operation_id', 128)->unique();
            $blueprint->string('tenant_id', 64)->nullable()->index();
            $blueprint->string('drive_id', 64)->index();
            $blueprint->string('node_id', 64)->index();
            $blueprint->string('source_revision_id', 64)->index();
            $blueprint->string('source_blob_id', 64)->index();
            $blueprint->string('derivative_kind', 64);
            $blueprint->string('pin_owner_type', 64);
            $blueprint->string('pin_reference_key', 191)->unique();
            $blueprint->string('actor_type', 64);
            $blueprint->string('actor_id', 64)->nullable();
            $blueprint->string('status', 32)->index();
            $blueprint->unsignedBigInteger('reserved_bytes')->default(0);
            $blueprint->string('quarantine_blob_id', 64)->nullable();
            $blueprint->string('result_revision_id', 64)->nullable();
            $blueprint->string('result_mime_type', 128)->nullable();
            $blueprint->unsignedBigInteger('result_size_bytes')->nullable();
            $blueprint->string('scan_status', 32)->nullable();
            $blueprint->string('failure_reason', 255)->nullable();
            $blueprint->timestamp('admitted_at')->nullable();
            $blueprint->timestamp('completed_at')->nullable();
            $blueprint->timestamp('released_at')->nullable();
            $blueprint->timestamps();
        });
    }

    public function down(): void
    {
        $container = Container::getInstance();
        $connection = $container->make(VaulterDatabase::class)->connection();
        $table = $container->make(DatabaseOptions::class)->table('derivative_intents');

        $connection->getSchemaBuilder()->dropIfExists($table);
    }
};
