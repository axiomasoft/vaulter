<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Media\Tests\TestCase;
use Vaulter\Testing\Concerns\WithoutDatabaseSchema;
use Vaulter\Testing\Support\TestGroups;

$unwrappedFeature = ['MediaAttachmentsTest.php', 'MediaConversionsTest.php', 'MediaAttachmentsPostgresTest.php'];
foreach (glob(__DIR__.'/Feature/*Test.php') as $file) {
    uses(TestCase::class, in_array(basename($file), $unwrappedFeature, true)
        ? DatabaseMigrations::class
        : RefreshDatabase::class)->in($file);
}
uses(TestCase::class, RefreshDatabase::class)->in(__DIR__.'/Observability', __DIR__.'/Doctor');

uses(TestCase::class)->in(__DIR__.'/Cas');

uses(TestCase::class, RefreshDatabase::class)->in(__DIR__.'/Recipes');
$unwrapped = ['BlobScopeKeyTest.php', 'ScopeKeyReconcileTest.php', 'BlobPinTransactionTest.php', 'BlobSnapshotConflictTest.php', 'PinSweepRaceTest.php'];
foreach (glob(__DIR__.'/Cas/*Test.php') as $file) {
    uses(in_array(basename($file), $unwrapped, true)
        ? DatabaseMigrations::class
        : RefreshDatabase::class)->in($file);
}

uses(TestCase::class)->in(__DIR__.'/Configuration', __DIR__.'/Console', __DIR__.'/Support');

// Database-free: these files run on the booted application without a schema; each one stayed green under
// WithoutDatabaseSchema (a test that reaches the database fails there).
uses(WithoutDatabaseSchema::class)->in(__DIR__.'/Configuration', __DIR__.'/Console', __DIR__.'/Support');

// Test groups: database, serial, extended, stand and the engine-only engine:* — see groups.php.
TestGroups::bind(__DIR__, 'media');
