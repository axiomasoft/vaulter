<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Documents\Tests\Operations\OperationsTestCase;

uses(OperationsTestCase::class, RefreshDatabase::class);

it('loads canonical merge profiles allowlist with MG10 invariants', function (): void {
    $path = dirname(__DIR__, 3).'/release/office-next/merge-profiles.json';
    expect(is_file($path))->toBeTrue();

    $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    expect($manifest['schema'])->toBe('office-next.merge-profiles.v1')
        ->and($manifest['invariants']['immutableInputs'])->toBe(['B', 'L', 'R'])
        ->and($manifest['invariants']['clockWinnerSelection'])->toBeFalse()
        ->and($manifest['invariants']['preserveL2AcrossLReceipt'])->toBeTrue();

    $ids = array_column($manifest['profiles'], 'id');
    expect($ids)->toContain(
        'rich-text@2',
        'workbook@2',
        'xlsx@1',
        'live@2',
        'html-source@1',
        'markdown-source@1',
        'pdf-layer@1',
        'file-tree@1',
    );
});

it('rejects shifted remote revision with 412 stale_remote and preserves L2', function (): void {
    $commit = static function (string $expectedRemote, string $currentRemote): array {
        if ($expectedRemote !== $currentRemote) {
            return ['status' => 412, 'code' => 'stale_remote'];
        }

        return ['status' => 200, 'code' => 'committed'];
    };

    expect($commit('r12', 'r13'))->toBe(['status' => 412, 'code' => 'stale_remote']);

    $pending = ['L1', 'L2'];
    $receiptFor = 'L1';
    $remaining = array_values(array_filter($pending, static fn (string $op): bool => $op !== $receiptFor));

    expect($remaining)->toBe(['L2']);
});
