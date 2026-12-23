<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Vaulter\Sync\CommandLedger;
use Vaulter\Sync\Http\SyncHost;
use Vaulter\Sync\Merge\CommitPlan;
use Vaulter\Sync\Merge\MergeOwner;

uses(RefreshDatabase::class);

it('requires a host, prevents scope spoofing and commits exactly one real owner receipt', function (): void {
    $command = ['operation_id' => 'op-test', 'action' => 'folder.create', 'payload_digest' => 'digest'];
    $this->postJson('/sync/v1/commands', $command)->assertStatus(503);

    $host = new class implements SyncHost
    {
        public int $writes = 0;

        public function scope(Request $request): array
        {
            return ['installation' => 'i', 'tenant' => 'a', 'actor' => 'u', 'client_binding' => 'b'];
        }

        public function apply(array $command): string
        {
            return 'owner-'.++$this->writes;
        }

        public function conflicts(array $preview): array
        {
            return ['server-conflict'];
        }
    };
    app()->instance(SyncHost::class, $host);
    $this->postJson('/sync/v1/commands', $command + ['tenant' => 'other'])->assertForbidden();
    $this->postJson('/sync/v1/commands', $command)->assertCreated()->assertJsonPath('owner_revision', 'owner-1');
    $this->postJson('/sync/v1/commands', $command)->assertOk()->assertJsonPath('status', 'duplicate');
    $this->postJson('/sync/v1/commands', ['action' => 'node.move'] + $command)->assertConflict();
    $this->getJson('/sync/v1/operations/op-test?actor=other')->assertForbidden();
    $this->getJson('/sync/v1/operations/op-test')->assertOk()->assertJsonPath('owner_revision', 'owner-1');
    expect($host->writes)->toBe(1);

    $owner = new class implements MergeOwner
    {
        public function execute(string $documentId, Closure $callback): mixed
        {
            return $callback();
        }

        public function canCommit(string $tenant, string $actor, string $documentId): bool
        {
            return $tenant === 'a';
        }

        public function currentMode(string $documentId): string
        {
            return 'snapshot';
        }

        public function currentRemoteRevision(string $documentId): string
        {
            return 'R2';
        }

        public function recordMergedRevision(string $documentId, CommitPlan $plan, string $mergedRevisionId): void
        {
            throw new LogicException('Stale revisions cannot be written.');
        }
    };
    app()->instance(MergeOwner::class, $owner);
    $this->postJson('/sync/v1/merge/preview', [
        'base_revision_id' => 'B', 'local_revision_id' => 'L', 'expected_remote_revision_id' => 'R2',
        'document_id' => 'D', 'conflict_ids' => [],
    ])->assertCreated()->assertJsonPath('conflict_ids', ['server-conflict']);
});

it('rolls back a reserved operation if the owner fails and permits one retry', function (): void {
    $ledger = app(CommandLedger::class);
    $input = [
        'installation' => 'i', 'tenant' => 'a', 'actor' => 'u', 'client_binding' => 'b',
        'operation_id' => 'op1', 'action' => 'file.commit', 'payload_digest' => 'digest',
    ];
    expect(fn () => $ledger->submit($input, fn () => throw new RuntimeException('owner failure')))
        ->toThrow(RuntimeException::class, 'owner failure');
    expect($ledger->status($input))->toBeNull();
    expect($ledger->submit($input, fn () => 'rev')['status'])->toBe('applied');
});
