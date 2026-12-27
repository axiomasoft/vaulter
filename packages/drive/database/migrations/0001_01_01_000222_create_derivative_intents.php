<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\Drive\Schema\DriveSchema;
use Vaulter\Schema\SchemaHelpers;
use Vaulter\Schema\VaulterMigration;

return new class extends VaulterMigration
{
    public function up(): void
    {
        $container = Container::getInstance();
        $helpers = $container->make(SchemaHelpers::class);
        if ($helpers->schemaConnection()->hasTable($helpers->table('derivative_intents'))) {
            return;
        }

        $container->make(DriveSchema::class)->create(entity: 'derivative_intents');
    }

    public function down(): void
    {
        Container::getInstance()->make(DriveSchema::class)->drop(entity: 'derivative_intents');
    }
};
