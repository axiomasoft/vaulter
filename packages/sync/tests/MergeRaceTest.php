<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Sync\CommandLedger;
use Vaulter\Sync\Merge\CommitPlan;
use Vaulter\Sync\Merge\MergeOwner;
use Vaulter\Sync\Merge\PlanService;

uses(RefreshDatabase::class);

test('third author moving remote revision after preview rejects commit without writing', function (): void {
    /** @var VaulterDatabase $db */
    $db = app(VaulterDatabase::class);
    $plans = new PlanService($db, new CommandLedger($db));

    $owner = new class implements MergeOwner
    {
        public string $remoteRevision = 'R2';

        public int $writes = 0;

        public function execute(string $documentId, Closure $callback): mixed
        {
            return $callback();
        }

        public function canCommit(string $tenant, string $actor, string $documentId): bool
        {
            return true;
        }

        public function currentRemoteRevision(string $documentId): ?string
        {
            return $this->remoteRevision;
        }

        public function currentMode(string $documentId): string
        {
            return 'snapshot';
        }

        public function recordMergedRevision(string $documentId, CommitPlan $plan, string $mergedRevisionId): void
        {
            $this->writes++;
            $this->remoteRevision = $mergedRevisionId;
        }
    };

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

    $result = $plans->commit(new CommitPlan(
        planId: $preview['plan_id'],
        operationId: 'op-race-1',
        installation: 'inst-1',
        tenant: 'tenant-a',
        actor: 'actor-1',
        clientBinding: 'device-1',
        digest: $preview['digest'],
        expectedRemoteRevisionId: 'R1',
        mode: 'snapshot',
        decisions: [['conflict_id' => 'c1', 'choice' => 'local']],
    ), $owner);

    expect($result['ok'])->toBeFalse()
        ->and($result['error_code'])->toBe('stale_remote')
        ->and($result['http_status'])->toBe(412)
        ->and($owner->writes)->toBe(0);
});

test('retry with different manual edit under same operation_id returns payload_digest_mismatch', function (): void {
    /** @var VaulterDatabase $db */
    $db = app(VaulterDatabase::class);
    $plans = new PlanService($db, new CommandLedger($db));

    $owner = new class implements MergeOwner
    {
        public string $remoteRevision = 'R1';

        public int $writes = 0;

        public function execute(string $documentId, Closure $callback): mixed
        {
            return $callback();
        }

        public function canCommit(string $tenant, string $actor, string $documentId): bool
        {
            return true;
        }

        public function currentRemoteRevision(string $documentId): ?string
        {
            return $this->remoteRevision;
        }

        public function currentMode(string $documentId): string
        {
            return 'snapshot';
        }

        public function recordMergedRevision(string $documentId, CommitPlan $plan, string $mergedRevisionId): void
        {
            $this->writes++;
            $this->remoteRevision = $mergedRevisionId;
        }
    };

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

    $plans->commit(new CommitPlan(
        planId: $preview['plan_id'],
        operationId: 'op-manual-1',
        installation: 'inst-1',
        tenant: 'tenant-a',
        actor: 'actor-1',
        clientBinding: 'device-1',
        digest: $preview['digest'],
        expectedRemoteRevisionId: 'R1',
        mode: 'snapshot',
        decisions: [['conflict_id' => 'c1', 'choice' => 'manual', 'content_digest' => 'sha256:manual-1']],
    ), $owner);

    $tampered = $plans->commit(new CommitPlan(
        planId: $preview['plan_id'],
        operationId: 'op-manual-1',
        installation: 'inst-1',
        tenant: 'tenant-a',
        actor: 'actor-1',
        clientBinding: 'device-1',
        digest: $preview['digest'],
        expectedRemoteRevisionId: 'R1',
        mode: 'snapshot',
        decisions: [['conflict_id' => 'c1', 'choice' => 'manual', 'content_digest' => 'sha256:manual-2']],
    ), $owner);

    expect($tampered['ok'])->toBeFalse()
        ->and($tampered['error_code'])->toBe('payload_digest_mismatch')
        ->and($owner->writes)->toBe(1);
});
