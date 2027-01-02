<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $connection = Container::getInstance()->make(VaulterDatabase::class)->connection();
        if ($connection->getDriverName() !== 'pgsql') {
            return;
        }

        $index = $connection->getQueryGrammar()->wrap($this->table('document_revision_payloads').'_content_gin');
        $connection->statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
    }

    public function down(): void
    {
        // Fresh installs also omit this unused index. Rolling back must not build it.
    }
};
