<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Vaulter\Schema\VaulterMigration;
use Vaulter\Webhooks\Schema\WebhooksSchema;

return new class extends VaulterMigration
{
    public function up(): void
    {
        Container::getInstance()->make(WebhooksSchema::class)->widenEndpointUrl();
    }

    public function down(): void
    {
        // Keep the wider column on rollback so existing URLs longer than 255 characters remain intact.
    }
};
