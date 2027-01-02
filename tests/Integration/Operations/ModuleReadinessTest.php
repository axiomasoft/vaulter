<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Vaulter\Exceptions\Modules\ModuleNotReadyException;
use Vaulter\Integration\Tests\TestCase;
use Vaulter\Modules\ModuleId;
use Vaulter\Operations\ModuleReadiness;
use Vaulter\Schema\ModuleSchemas;

uses(TestCase::class, RefreshDatabase::class);

/** Runs $callback and returns how many queries it ran. */
function readinessQueries(Closure $callback): int
{
    $queries = 0;
    Event::listen(QueryExecuted::class, static function () use (&$queries): void {
        $queries++;
    });
    $callback();

    return $queries;
}

it('queries nothing until the first write, once for it and never again for a ready module', function (): void {
    $readiness = null;

    expect(readinessQueries(static function () use (&$readiness): void {
        $readiness = app()->make(ModuleReadiness::class);
    }))->toBe(0)
        ->and(readinessQueries(static fn () => $readiness->assertReady(new ModuleId('drive'))))->toBe(1)
        ->and(readinessQueries(static fn () => $readiness->assertReady(new ModuleId('drive'))))->toBe(0)
        ->and(readinessQueries(static fn () => $readiness->assertReady(new ModuleId('media'))))->toBe(0)
        ->and(app(ModuleReadiness::class))->toBe(app(ModuleReadiness::class));
});

it('refuses a module whose tables are missing and checks it again on the next write', function (): void {
    config()->set('vaulter.database.table_prefix', 'absent_');
    app()->forgetInstance(ModuleReadiness::class);
    $readiness = app()->make(ModuleReadiness::class);

    try {
        $readiness->assertReady(new ModuleId('drive'));
        $this->fail('A module without its tables was ready.');
    } catch (ModuleNotReadyException $refused) {
        expect($refused->problemCode())->toBe('module_not_ready')
            ->and($refused->httpStatus())->toBe(503)
            ->and($refused->getMessage())->toContain('absent_outbox');
    }

    app(ModuleSchemas::class)->createAll();
    expect(readinessQueries(static fn () => $readiness->assertReady(new ModuleId('drive'))))->toBe(1);
    app(ModuleSchemas::class)->dropAll();
    config()->set('vaulter.database.table_prefix', 'v_');
});

it('recognizes PostgreSQL tables without granting the restricted execution role data privileges', function (): void {
    $role = 'vaulter_readiness_'.bin2hex(random_bytes(6));
    $schema = (string) DB::scalar('select current_schema()');
    expect($schema)->toBe('public');
    DB::statement("create role {$role} nologin nosuperuser nocreatedb nocreaterole noinherit");
    DB::statement("grant usage on schema public to {$role}");
    DB::statement("set local role {$role}");
    try {
        expect(DB::scalar("select count(*) from information_schema.tables where table_schema = 'public' and table_name = 'v_outbox_consumers'"))->toBe(0);
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $privilege) {
            expect(DB::scalar("select pg_catalog.has_table_privilege(current_user, 'public.v_outbox_consumers', ?)", [$privilege]))->toBeFalse();
        }
        app()->forgetInstance(ModuleReadiness::class);
        $readiness = app(ModuleReadiness::class);
        expect(readinessQueries(static fn () => $readiness->assertReady(new ModuleId('drive'))))->toBe(1)
            ->and(readinessQueries(static fn () => $readiness->assertReady(new ModuleId('drive'))))->toBe(0);
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $privilege) {
            expect(DB::scalar("select pg_catalog.has_table_privilege(current_user, 'public.v_outbox_consumers', ?)", [$privilege]))->toBeFalse();
        }
    } finally {
        DB::statement('reset role');
    }
})->skip(fn (): bool => env('DB_CONNECTION') !== 'pgsql', 'PostgreSQL catalog and role visibility.');

it('refuses a PostgreSQL table shadowed by a relation of the wrong kind', function (): void {
    $schema = 'vaulter_shadow_'.bin2hex(random_bytes(6));
    DB::statement("create schema {$schema}");
    DB::statement("create view {$schema}.v_outbox_consumers as select 1 as consumer_id");
    DB::statement("set local search_path to {$schema}, public");
    app()->forgetInstance(ModuleReadiness::class);
    $readiness = app(ModuleReadiness::class);
    try {
        expect(fn () => $readiness->assertReady(new ModuleId('drive')))
            ->toThrow(ModuleNotReadyException::class, 'v_outbox_consumers');
        DB::statement("drop view {$schema}.v_outbox_consumers");
        expect(readinessQueries(static fn () => $readiness->assertReady(new ModuleId('drive'))))->toBe(1);
    } finally {
        DB::statement('set local search_path to public');
    }
})->skip(fn (): bool => env('DB_CONNECTION') !== 'pgsql', 'PostgreSQL search path visibility.');

it('refuses a module that is not active', function (): void {
    expect(fn () => app(ModuleReadiness::class)->assertReady(new ModuleId('absent')))
        ->toThrow(ModuleNotReadyException::class, 'not active');
});

it('lists the tables by the module that owns them, from the schema class of each manifest', function (): void {
    $schemas = app(ModuleSchemas::class);
    $owned = $schemas->allEntities();

    expect($schemas->entitiesOf('core'))->toBe(['outbox', 'outbox_consumers', 'outbox_deliveries', 'idempotency_keys'])
        ->and($schemas->entitiesOf('media'))->toBe(['blobs', 'blob_references', 'media_attachments', 'media_conversions', 'media_slots'])
        ->and($schemas->entitiesOf('webhooks'))->toBe(['webhook_endpoints', 'webhook_deliveries'])
        ->and($schemas->entitiesOf('filament'))->toBe([])
        ->and($schemas->entitiesOf('documents'))->toBe([])
        ->and($owned)->toContain('nodes', 'blobs', 'outbox', 'webhook_endpoints')
        ->and(array_unique($owned))->toHaveCount(count($owned));
});
