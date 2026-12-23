<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sync\CommandLedger;
use Vaulter\Sync\OperationStatus;

uses(RefreshDatabase::class);

test('submit applies once and replays as duplicate with same digest', function (): void {
    /** @var VaulterDatabase $db */
    $db = app(VaulterDatabase::class);
    $ledger = new CommandLedger($db);

    $calls = 0;
    $command = [
        'installation' => 'inst-1',
        'tenant' => 'tenant-a',
        'actor' => 'user-1',
        'client_binding' => 'conn-1',
        'operation_id' => 'op-001',
        'action' => 'folder.create',
        'payload_digest' => 'sha256:abc',
    ];

    $first = $ledger->submit($command, static function () use (&$calls): string {
        $calls++;

        return 'rev-1';
    });
    $second = $ledger->submit($command, static function () use (&$calls): string {
        $calls++;

        return 'rev-2';
    });

    expect($calls)->toBe(1)
        ->and($first['status'])->toBe(OperationStatus::Applied->value)
        ->and($first['owner_revision'])->toBe('rev-1')
        ->and($second['status'])->toBe(OperationStatus::Duplicate->value)
        ->and($second['owner_revision'])->toBe('rev-1');
});

test('submit rejects payload digest mismatch with conflict', function (): void {
    /** @var VaulterDatabase $db */
    $db = app(VaulterDatabase::class);
    $ledger = new CommandLedger($db);

    $base = [
        'installation' => 'inst-1',
        'tenant' => 'tenant-a',
        'actor' => 'user-1',
        'client_binding' => 'conn-1',
        'operation_id' => 'op-002',
        'action' => 'node.rename',
        'payload_digest' => 'sha256:first',
    ];

    $ledger->submit($base, static fn (): string => 'rev-1');
    $conflict = $ledger->submit([...$base, 'payload_digest' => 'sha256:tampered'], static fn (): string => 'rev-2');

    expect($conflict['status'])->toBe(OperationStatus::Conflict->value)
        ->and($conflict['error_code'])->toBe('payload_digest_mismatch');
});

test('expired ledger window returns unknown instead of re-applying', function (): void {
    /** @var VaulterDatabase $db */
    $db = app(VaulterDatabase::class);
    $ledger = new CommandLedger($db, windowSeconds: -1);

    $calls = 0;
    $command = [
        'installation' => 'inst-1',
        'tenant' => 'tenant-a',
        'actor' => 'user-1',
        'client_binding' => 'conn-1',
        'operation_id' => 'op-003',
        'action' => 'file.commit',
        'payload_digest' => 'sha256:xyz',
    ];

    $ledger->submit($command, static function () use (&$calls): string {
        $calls++;

        return 'rev-1';
    });
    $retry = $ledger->submit($command, static function () use (&$calls): string {
        $calls++;

        return 'rev-2';
    });

    expect($calls)->toBe(1)
        ->and($retry['status'])->toBe(OperationStatus::Unknown->value)
        ->and($retry['error_code'])->toBe('sync_window_expired');
});
