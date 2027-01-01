<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Testing\Support\TestGroups;
use Vaulter\Webhooks\Models\WebhookEndpoint;
use Vaulter\Webhooks\Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class)->in('Webhooks', 'Http', 'Feature', 'Outbox', 'Console', 'Configuration', 'Modules', 'Schema');

// Committed rows: the forked races and the commit-time tests need a connection of their own to see the fixtures,
// and RefreshDatabase's wrapping transaction would hide them. DatabaseMigrations migrates fresh and commits.
// Migration tests also need committed state because MySQL implicitly commits DDL.
uses(TestCase::class, DatabaseMigrations::class)->in('Events', 'Concurrency', 'Migrations');

uses(TestCase::class)->in('Observability');

// Test groups: database, serial, extended, stand and the engine-only engine:* — see groups.php.
TestGroups::bind(__DIR__, 'webhooks');

/** The ETag of an endpoint as the API shows it: kind, id and the stored version. */
function webhookTag(int|string $id, ?int $version = null): string
{
    $version ??= (int) WebhookEndpoint::query()->whereKey($id)->value('version');

    return '"webhook-endpoint.'.$id.'.'.$version.'"';
}
