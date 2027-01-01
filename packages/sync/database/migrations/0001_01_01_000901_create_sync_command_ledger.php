<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Vaulter\Sync\CommandLedger;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(CommandLedger::TABLE, static function (Blueprint $table): void {
            $table->string('installation');
            $table->string('tenant');
            $table->string('actor');
            $table->string('client_binding');
            $table->string('operation_id');
            $table->string('action');
            $table->string('payload_digest');
            $table->string('base_remote_revision')->nullable();
            $table->string('upload_handle')->nullable();
            $table->string('status');
            $table->string('owner_revision')->nullable();
            $table->string('error_code')->nullable();
            $table->string('recorded_at');
            $table->string('expires_at');

            $table->primary(
                ['installation', 'tenant', 'actor', 'client_binding', 'operation_id'],
                'sync_command_ledger_pk',
            );
            $table->index(['tenant', 'actor', 'client_binding'], 'sync_command_ledger_scope_idx');
            $table->index(['expires_at'], 'sync_command_ledger_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(CommandLedger::TABLE);
    }
};
