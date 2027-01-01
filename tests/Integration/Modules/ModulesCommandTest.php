<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Packman\Doctor\Contracts\DoctorCheck;
use Vaulter\CoreModule;
use Vaulter\Doctor\Checks\ProductionInvariantsCheck;
use Vaulter\Integration\Tests\TestCase;
use Vaulter\Kernel;
use Vaulter\Modules\ModuleDeclarations;
use Vaulter\Modules\SlotContribution;
use Vaulter\Testing\Concerns\WithoutDatabaseSchema;
use Vaulter\Webhooks\WebhooksModule;

uses(TestCase::class, WithoutDatabaseSchema::class);

/** @return array<string, array<string, mixed>> the modules of `vaulter:modules --json`, by id */
function modulesJson(): array
{
    expect(Artisan::call('vaulter:modules', ['--json' => true]))->toBe(0);
    $document = json_decode(trim(Artisan::output()), true, flags: JSON_THROW_ON_ERROR);

    expect($document['valid'])->toBeTrue()
        ->and($document['fingerprint'])->toBe(app(Kernel::class)->fingerprint())
        ->and($document['reasons'])->toBe([]);

    return array_column($document['modules'], null, 'id');
}

it('lists every offered module with its policy, activation and reason', function (): void {
    $modules = modulesJson();

    expect($modules['core'])->toMatchArray(['manifest' => CoreModule::class, 'protocol' => '1.0', 'policy' => 'auto', 'active' => true, 'reason' => 'default'])
        ->and($modules['webhooks'])->toMatchArray(['manifest' => WebhooksModule::class, 'protocol' => '1.0', 'policy' => 'opt-in', 'active' => false, 'reason' => 'default'])
        ->and($modules['core'])->toHaveKey('package');
});

it('shows the schema migrations the database has not run', function (): void {
    $modules = modulesJson();

    // No schema in this suite: every create-migration of the core is pending, and those of the webhooks package.
    expect($modules['core']['schema_pending'])->toHaveCount(count(glob(__DIR__.'/../../../packages/core/database/migrations/*.php') ?: []))
        ->and($modules['webhooks']['schema_pending'])->toBe([
            '0001_01_01_000401_create_v_webhook_endpoints_table',
            '0001_01_01_000402_create_v_webhook_deliveries_table',
            '0001_01_01_000403_add_endpoint_feed_index_to_v_webhook_deliveries_table',
            '0001_01_01_000404_add_endpoint_foreign_key_index_to_v_webhook_deliveries_table',
            '0001_01_01_000405_add_dispatch_count_to_v_webhook_deliveries_table',
            '0001_01_01_000406_add_long_url_support_to_v_webhook_endpoints_table',
        ]);
});

it('shows the slots a module defines and the contributions it makes', function (): void {
    $slots = array_column(modulesJson()['core']['slots'], null, 'slot');

    $module = new CoreModule;
    $builder = ModuleDeclarations::buildOffered($module::class);
    $declaredChecks = array_filter($builder->contributions(), static fn (SlotContribution $contribution): bool => $contribution->slot === DoctorCheck::class);

    // The command reports what the module declares, so the count comes from the declaration
    // itself instead of a number that goes stale with every new doctor check.
    expect($slots[DoctorCheck::class]['role'])->toBe('defines')
        ->and($slots[DoctorCheck::class]['contributions'])->toBe(count($declaredChecks))
        ->and($declaredChecks)->not->toBeEmpty();

    $invariants = array_values(array_filter($builder->contributions(), static fn (SlotContribution $contribution): bool => $contribution->slot === DoctorCheck::class && $contribution->key === 'core.production_invariants'));
    expect($invariants)->toHaveCount(1)
        ->and($invariants[0]->implementation)->toBe(ProductionInvariantsCheck::class);
});

it('prints a table with the fingerprint', function (): void {
    // expectsOutputToContain consumes one written line per expectation: assert the table as a whole.
    $exit = Artisan::call('vaulter:modules');
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toMatch('/webhooks\s*\|[^\n]*opt-in[^\n]*no \(default\)/')
        ->and($output)->toContain('fingerprint '.app(Kernel::class)->fingerprint());
});
