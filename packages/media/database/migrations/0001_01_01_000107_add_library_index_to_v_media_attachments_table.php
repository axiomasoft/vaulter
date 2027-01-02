<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        $schema = $this->schema();
        $name = $this->table('media_attachments');
        $index = $name.'_tenant_blob_id_idx';
        if ($schema->hasIndex($name, $index)) {
            return;
        }

        $schema->table($name, static function (Blueprint $table) use ($index): void {
            $table->index(['tenant_id', 'blob_id', 'id'], $index);
        });
    }

    public function down(): void
    {
        $this->schema()->table($this->table('media_attachments'), static function (Blueprint $table): void {
            $table->dropIndex($table->getTable().'_tenant_blob_id_idx');
        });
    }
};
