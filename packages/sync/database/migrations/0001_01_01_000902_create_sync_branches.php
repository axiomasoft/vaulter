<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Vaulter\Sync\Branches\BranchRepository;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(BranchRepository::TABLE, static function (Blueprint $table): void {
            $table->string('branch_id')->primary();
            $table->string('tenant');
            $table->string('actor');
            $table->string('client_binding');
            $table->string('document_id');
            $table->string('external_name')->nullable();
            $table->string('base_revision_id');
            $table->string('base_digest');
            $table->string('local_revision_id')->nullable();
            $table->string('local_operation_id')->nullable();
            $table->string('remote_revision_id')->nullable();
            $table->string('state');
            $table->string('backup_epoch')->nullable();
            $table->string('pin_reference_key')->nullable();
            $table->string('created_at');
            $table->string('expires_at');
            $table->string('committed_at')->nullable();

            $table->index(['document_id', 'state'], 'sync_branches_doc_state_idx');
            $table->index(['tenant', 'actor', 'client_binding'], 'sync_branches_scope_idx');
            $table->index(['base_revision_id'], 'sync_branches_base_rev_idx');
            $table->index(['expires_at'], 'sync_branches_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(BranchRepository::TABLE);
    }
};
