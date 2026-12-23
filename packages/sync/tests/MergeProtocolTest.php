<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sync\CommandLedger;
use Vaulter\Sync\Merge\CommitPlan;
use Vaulter\Sync\Merge\MergeOwner;
use Vaulter\Sync\Merge\PlanService;
use Vaulter\Sync\OperationStatus;

uses(RefreshDatabase::class);

function fakeMergeOwner(string $remoteRevision, string $mode = 'snapshot', bool $allowed = true): MergeOwner
{
    return new class($remoteRevision, $mode, $allowed) implements MergeOwner
    {
        public int $writes = 0;

        public function __construct(
            public string $remoteRevision,
            public string $mode,
            public bool $allowed,
        ) {}

        public function execute(string $documentId, Closure $callback): mixed
        {
            return $callback();
        }

        public function canCommit(string $tenant, string $actor, string $documentId): bool
        {
            return $this->allowed;
        }

        public function currentRemoteRevision(string $documentId): ?string
        {
            return $this->remoteRevision;
        }

        public function currentMode(string $documentId): string
        {
            return $this->mode;
        }

        public function recordMergedRevision(string $documentId, CommitPlan $plan, string $mergedRevisionId): void
        {
            $this->writes++;
            $this->remoteRevision = $mergedRevisionId;
        }
    };
}

test('preview and commit reject foreign plan, incomplete decisions, duplicate decisions, and mode mismatch', function (): void {
    /** @var VaulterDatabase $db */
    $db = app(VaulterDatabase::class);
    $plans = new PlanService($db, new CommandLedger($db));
    $owner = fakeMergeOwner('R1');

    $preview = $plans->preview([
        'tenant' => 'tenant-a',
        'actor' => 'actor-1',
        'client_binding' => 'device-1',
        'document_id' => 'doc-1',
        'base_revision_id' => 'B',
        'local_revision_id' => 'L',
        'expected_remote_revision_id' => 'R1',
        'mode' => 'snapshot',
        'conflict_ids' => ['c1', 'c2'],
    ]);

    $foreign = $plans->commit(new CommitPlan(
        planId: $preview['plan_id'],
        operationId: 'op-foreign',
        installation: 'inst-1',
        tenant: 'tenant-a',
        actor: 'actor-2',
        clientBinding: 'device-1',
        digest: $preview['digest'],
        expectedRemoteRevisionId: 'R1',
        mode: 'snapshot',
        decisions: [
            ['conflict_id' => 'c1', 'choice' => 'local'],
            ['conflict_id' => 'c2', 'choice' => 'remote'],
        ],
    ), $owner);
    expect($foreign['error_code'])->toBe('foreign_plan');

    $incomplete = $plans->commit(new CommitPlan(
        planId: $preview['plan_id'],
        operationId: 'op-incomplete',
        installation: 'inst-1',
        tenant: 'tenant-a',
        actor: 'actor-1',
        clientBinding: 'device-1',
        digest: $preview['digest'],
        expectedRemoteRevisionId: 'R1',
        mode: 'snapshot',
        decisions: [['conflict_id' => 'c1', 'choice' => 'local']],
    ), $owner);
    expect($incomplete['error_code'])->toBe('incomplete_decisions');

    $duplicate = $plans->commit(new CommitPlan(
        planId: $preview['plan_id'],
        operationId: 'op-dup',
        installation: 'inst-1',
        tenant: 'tenant-a',
        actor: 'actor-1',
        clientBinding: 'device-1',
        digest: $preview['digest'],
        expectedRemoteRevisionId: 'R1',
        mode: 'snapshot',
        decisions: [
            ['conflict_id' => 'c1', 'choice' => 'local'],
            ['conflict_id' => 'c1', 'choice' => 'remote'],
        ],
    ), $owner);
    expect($duplicate['error_code'])->toBe('duplicate_decision');

    $owner->mode = 'live';
    $modeMismatch = $plans->commit(new CommitPlan(
        planId: $preview['plan_id'],
        operationId: 'op-mode',
        installation: 'inst-1',
        tenant: 'tenant-a',
        actor: 'actor-1',
        clientBinding: 'device-1',
        digest: $preview['digest'],
        expectedRemoteRevisionId: 'R1',
        mode: 'snapshot',
        decisions: [
            ['conflict_id' => 'c1', 'choice' => 'local'],
            ['conflict_id' => 'c2', 'choice' => 'remote'],
        ],
    ), $owner);
    expect($modeMismatch['error_code'])->toBe('mode_mismatch');
    expect($owner->writes)->toBe(0);
});

test('commit runs afterCommit side effect outside owner callback and replays duplicate safely', function (): void {
    /** @var VaulterDatabase $db */
    $db = app(VaulterDatabase::class);
    $plans = new PlanService($db, new CommandLedger($db));
    $owner = fakeMergeOwner('R1');

    $preview = $plans->preview([
        'tenant' => 'tenant-a',
        'actor' => 'actor-1',
        'client_binding' => 'device-1',
        'document_id' => 'doc-1',
        'base_revision_id' => 'B',
        'local_revision_id' => 'L',
        'expected_remote_revision_id' => 'R1',
        'mode' => 'snapshot',
        'conflict_ids' => ['c1'],
    ]);

    $plan = new CommitPlan(
        planId: $preview['plan_id'],
        operationId: 'op-commit-1',
        installation: 'inst-1',
        tenant: 'tenant-a',
        actor: 'actor-1',
        clientBinding: 'device-1',
        digest: $preview['digest'],
        expectedRemoteRevisionId: 'R1',
        mode: 'snapshot',
        decisions: [['conflict_id' => 'c1', 'choice' => 'local']],
    );

    $sideEffects = 0;
    $first = $plans->commit($plan, $owner, static function () use (&$sideEffects): void {
        $sideEffects++;
    });
    $replay = $plans->commit($plan, $owner, static function () use (&$sideEffects): void {
        $sideEffects++;
    });

    expect($first['status'])->toBe(OperationStatus::Applied->value)
        ->and($replay['status'])->toBe(OperationStatus::Duplicate->value)
        ->and($replay['merged_revision_id'])->toBe($first['merged_revision_id'])
        ->and($owner->writes)->toBe(1)
        ->and($sideEffects)->toBe(1);
});
