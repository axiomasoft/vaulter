<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Vaulter\Http\Middleware\AddApiVersionHeader;
use Vaulter\Http\Problems\ProblemCatalog;
use Vaulter\Sync\Branches\BranchRepository;
use Vaulter\Sync\Branches\BranchRetention;
use Vaulter\Sync\CommandLedger;
use Vaulter\Sync\Http\SyncHost;
use Vaulter\Sync\Merge\CommitPlan;
use Vaulter\Sync\Merge\MergeOwner;
use Vaulter\Sync\Merge\PlanService;

uses(RefreshDatabase::class);

it('requires a host, prevents scope spoofing and commits exactly one real owner receipt', function (): void {
    $command = ['operation_id' => 'op-test', 'action' => 'folder.create', 'payload_digest' => 'digest'];
    $unavailable = $this->postJson('/sync/v1/commands', $command)
        ->assertStatus(503)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader(AddApiVersionHeader::HEADER, AddApiVersionHeader::VERSION)
        ->assertHeader('X-Request-Id')
        ->assertJsonPath('type', ProblemCatalog::TYPE_BASE.'sync_host_unavailable')
        ->assertJsonPath('title', 'Sync host unavailable')
        ->assertJsonPath('status', 503)
        ->assertJsonPath('code', 'sync_host_unavailable')
        ->assertJsonPath('retryable', 'with_backoff');

    expect($unavailable->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($unavailable->json('detail'))->toBeString()->not->toBeEmpty()
        ->and($unavailable->json('request_id'))->toBe($unavailable->headers->get('X-Request-Id'));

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

    $mismatch = $this->postJson('/sync/v1/commands', $command + ['tenant' => 'other'])
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader(AddApiVersionHeader::HEADER, AddApiVersionHeader::VERSION)
        ->assertHeader('X-Request-Id')
        ->assertJsonPath('type', ProblemCatalog::TYPE_BASE.'scope_mismatch')
        ->assertJsonPath('title', 'Sync scope mismatch')
        ->assertJsonPath('status', 403)
        ->assertJsonPath('code', 'scope_mismatch')
        ->assertJsonPath('retryable', 'never');

    expect($mismatch->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($mismatch->json('detail'))->toBeString()->not->toBeEmpty();

    $this->postJson('/sync/v1/commands', $command)->assertCreated()->assertJsonPath('owner_revision', 'owner-1');
    $this->postJson('/sync/v1/commands', $command)->assertOk()->assertJsonPath('status', 'duplicate');
    $this->postJson('/sync/v1/commands', ['action' => 'node.move'] + $command)->assertConflict();
    $this->getJson('/sync/v1/operations/op-test?actor=other')
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'scope_mismatch');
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

it('resets scoped sync services between Octane requests', function (): void {
    $first = [
        CommandLedger::class => app(CommandLedger::class),
        BranchRepository::class => app(BranchRepository::class),
        BranchRetention::class => app(BranchRetention::class),
        PlanService::class => app(PlanService::class),
    ];

    app()->forgetScopedInstances();

    foreach ($first as $service => $instance) {
        expect(app($service))->not->toBe($instance, $service);
    }
});
