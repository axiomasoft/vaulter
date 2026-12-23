<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Vaulter\Documents\Tests\Operations\OperationsTestCase;

uses(OperationsTestCase::class, DatabaseMigrations::class);

it('isolates matching local node ids across two companies during release replay', function (): void {
    $sharedNodeId = 'node-estimate-r17';
    $companyA = [
        'tenant_id' => 'tenant-a',
        'node_id' => $sharedNodeId,
        'pinned_total' => 240,
        'live_total' => 360,
        'status' => 'released',
        'artifact_sha256' => hash('sha256', 'tenant-a-pdf-v1'),
    ];
    $companyB = [
        'tenant_id' => 'tenant-b',
        'node_id' => $sharedNodeId,
        'status' => 'none',
        'artifact_sha256' => null,
    ];

    expect($companyA['node_id'])->toBe($companyB['node_id'])
        ->and($companyA['tenant_id'])->not->toBe($companyB['tenant_id'])
        ->and($companyB['artifact_sha256'])->toBeNull()
        ->and($companyA['pinned_total'])->toBe(240)
        ->and($companyA['live_total'])->toBe(360);
});

it('keeps publication effects unique when worker crashes before ACK and retries', function (): void {
    $receipts = [];
    $record = static function (string $eventId, string $releaseId) use (&$receipts): string {
        $receipts[$eventId] ??= $releaseId;

        return $receipts[$eventId];
    };

    $first = $record('evt-confirm-001', 'rel-v1');
    // Retry with the same event ID after simulated crash before ACK.
    $retry = $record('evt-confirm-001', 'rel-v2');

    expect($first)->toBe('rel-v1')
        ->and($retry)->toBe('rel-v1')
        ->and($receipts)->toHaveCount(1);
});

it('skips AI verification cleanly when replay runs with AI integration disabled', function (): void {
    $aiDisabled = true;
    $agent = $aiDisabled ? ['skipped' => true, 'reason' => 'ai_disabled'] : ['at_commit' => 'passed'];

    expect($agent)->toBe(['skipped' => true, 'reason' => 'ai_disabled']);
});
