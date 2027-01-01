<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Vaulter\Idempotency\IdempotencyStore;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $schema = $this->schema();
        $table = $this->table(IdempotencyStore::ENTITY);
        $index = $table.'_request_hash_v2_idx';
        if ($schema->hasIndex($table, $index)) {
            return;
        }

        $connection = $schema->getConnection();
        if ($connection->getDriverName() === 'pgsql') {
            $grammar = $connection->getQueryGrammar();
            $connection->statement("CREATE INDEX CONCURRENTLY {$grammar->wrap($index)} ON {$grammar->wrapTable($table)} (request_hash_v2)");

            return;
        }

        $schema->table($table, static fn (Blueprint $blueprint) => $blueprint->index('request_hash_v2', $index));
    }

    public function down(): void
    {
        $schema = $this->schema();
        $table = $this->table(IdempotencyStore::ENTITY);
        $index = $table.'_request_hash_v2_idx';
        if (!$schema->hasIndex($table, $index)) {
            return;
        }

        $connection = $schema->getConnection();
        if ($connection->getDriverName() === 'pgsql') {
            $connection->statement("DROP INDEX CONCURRENTLY {$connection->getQueryGrammar()->wrap($index)}");

            return;
        }

        $schema->table($table, static fn (Blueprint $blueprint) => $blueprint->dropIndex($index));
    }
};
