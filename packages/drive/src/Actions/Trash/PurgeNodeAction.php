<?php

declare(strict_types=1);

namespace Vaulter\Drive\Actions\Trash;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Vaulter\Custody\NodeDeletionGuard as CustodyNodeDeletionGuard;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Access\OperationGuard;
use Vaulter\Drive\Content\FileContentLifecycle;
use Vaulter\Drive\Content\NodeContentLifecycleRegistry;
use Vaulter\Drive\Contracts\Deletion\DriveContext as DeletionDriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard as LegacyDeletionGuard;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Data\Snapshots\Mapping\NodeSnapshotMapper;
use Vaulter\Drive\Data\Trash\PurgeNodeInput;
use Vaulter\Drive\Enums\Events\DriveEventType;
use Vaulter\Drive\Enums\NodeKind;
use Vaulter\Drive\Events\Access\EffectivePermissionsChanged;
use Vaulter\Drive\Events\Nodes\NodePurged;
use Vaulter\Drive\Exceptions\Nodes\InvalidDestinationException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotTrashedException;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Operations\NodeLocator;
use Vaulter\Drive\Operations\NodeSequence;
use Vaulter\Drive\Quota\QuotaCalculator;
use Vaulter\Drive\Repositories\DriveStoreRepository;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Repositories\NodeStoreRepository;
use Vaulter\Drive\Support\DriveLifecycle;
use Vaulter\Drive\Support\TreeGuard;
use Vaulter\Events\EventRecorder;

#[Internal]
final readonly class PurgeNodeAction
{
    public function __construct(
        private NodeReadRepository $nodes,
        private NodeStoreRepository $store,
        private DriveStoreRepository $storageStore,
        private QuotaCalculator $quota,
        private VaulterDatabase $database,
        private TreeGuard $tree,
        private NodeContentLifecycleRegistry $lifecycles,
        private NodeSequence $sequence,
        private DriveLifecycle $lifecycle,
        private EventRecorder $recorder,
        private NodeSnapshotMapper $snapshots,
        private LegacyDeletionGuard $legacyGuard,
        private NodeDeletionGuard $deletionGuard,
        private CustodyNodeDeletionGuard $custodyGuard = new CustodyNodeDeletionGuard,
    ) {}

    public function execute(DriveContext $context, PurgeNodeInput $data): void
    {
        if ($data->bypassTrashRequirement && (!$context->actor->isSystem() || $context->actor->ref()->reason !== OperationGuard::PURGE_REASON)) {
            throw new InvalidArgumentException('[Vaulter] Only the system actor "'.OperationGuard::PURGE_REASON.'" may purge a node that is not in the trash.');
        }
        $node = app(NodeLocator::class)->find(context: $context, key: $data->node, includeTrashed: true);
        $this->purge($context, $node, $data);
    }

    /** Recheck the retention window on the locked root before erasing its subtree. */
    public function purgeExpired(DriveContext $context, Node $candidate, Carbon $threshold): int
    {
        return $this->purge($context, $candidate, new PurgeNodeInput(node: $candidate), $threshold);
    }

    private function purge(DriveContext $context, Node $node, PurgeNodeInput $data, ?Carbon $threshold = null): int
    {
        return $this->database->transaction(function () use ($node, $context, $data, $threshold): int {
            $this->database->lockAggregate('drives', $context->driveId());
            $this->storageStore->lock($context->driveId());
            $this->lifecycle->assertWritable($context);
            if ($threshold !== null) {
                $candidate = $this->nodes->trashedBefore($threshold)->whereKey($node->id)->first();
                if ($candidate === null) {
                    return 0;
                }
                $node = $candidate;
            }
            $ids = array_values($this->nodes->subtree($node)->modelKeys());
            [$locked, $ancestors] = NodeDeletionCheck::lockNodes($this->tree, $this->nodes, $node, $ids);
            $current = $this->tree->locked($locked, $node->id);
            if ($threshold !== null && ($current->trashed_at === null || $current->trashed_at->gt($threshold)
                || (string) $current->trash_root_id !== (string) $current->id)) {
                return 0;
            }
            $this->sequence->assertExpected(locked: $current, expected: $data->expectedSequence);
            $this->tree->assertNotRoot(node: $current, operation: 'delete');
            if ($current->trashed_at === null && !$data->bypassTrashRequirement) {
                throw NodeNotTrashedException::forNode($current);
            }
            $documentIds = [];
            foreach ($locked as $member) {
                if (!$this->tree->sameStorage($member, $context->driveId())) {
                    throw InvalidDestinationException::otherDrive($member, $context->driveId());
                }
                if ($member->kind === NodeKind::Document) {
                    $documentIds[] = $member->id;
                }
                if ($member->kind !== NodeKind::Folder) {
                    $this->lifecycles->forKind($member->kind);
                }
                $custodyState = CustodyNodeDeletionGuard::extractFromProperties($member->properties);
                if ($custodyState !== []) {
                    $this->custodyGuard->assertDeletable($custodyState, operation: CustodyNodeDeletionGuard::OPERATION_PURGE);
                }
            }
            if ($ancestors !== []) {
                /** @var iterable<int, Node> $ancestorRows */
                $ancestorRows = $current->newQuery()
                    ->whereIn('id', $ancestors)
                    ->whereNotNull('properties')
                    ->get(['id', 'properties']);
                foreach ($ancestorRows as $ancestor) {
                    $ancestorCustody = CustodyNodeDeletionGuard::extractFromProperties($ancestor->properties);
                    if ($ancestorCustody !== []) {
                        $this->custodyGuard->assertDeletable($ancestorCustody, operation: CustodyNodeDeletionGuard::OPERATION_PURGE);
                    }
                }
            }
            $this->deletionGuard->assertDeletable(NodeDeletionCheck::forSubtree('purge_node', $context, $current, $locked, $ancestors));
            $this->legacyGuard->assertCanDelete(new DeletionDriveContext(
                tenantId: $context->drive->tenant_id,
                driveId: $context->driveId(),
                nodeIds: $ids,
                operation: 'node.purge',
            ));
            // Every retained revision of every purged file leaves the quota.
            $freedBytes = app(FileContentLifecycle::class)->preparePurge($locked);
            foreach (array_chunk($documentIds, 500) as $chunk) {
                $freedBytes += $this->quota->documentBytes($chunk);
            }
            if ($freedBytes > 0) {
                $this->storageStore->adjustUsedBytes(storage: $context->drive, delta: -$freedBytes);
            }
            $fileNodes = [];
            $fileLifecycle = null;
            foreach ($locked as $member) {
                if ($member->kind === NodeKind::Folder) {
                    continue;
                }
                $handler = $this->lifecycles->forKind($member->kind);
                if ($handler instanceof FileContentLifecycle) {
                    $fileLifecycle = $handler;
                    $fileNodes[] = $member;
                } else {
                    $handler->purge(context: $context, node: $this->snapshots->facts($member));
                }
            }
            $fileLifecycle?->purgeMany($context, $fileNodes);
            // Physical deletion in this same transaction preserves all payload FK cascades.
            $this->store->purgeSubtree(collect($ids));
            $this->recorder->record(new NodePurged(storageId: $context->driveId(), nodeIds: $ids, freedBytes: $freedBytes,
                tenantId: $context->drive->tenant_id, profile: $context->drive->profile, actor: $context->actor->ref(), correlationId: $context->correlationId));
            $this->recorder->record(EffectivePermissionsChanged::forPurgedSubtree(drive: $context->drive, nodeId: $current->getKey(), reason: DriveEventType::NodePurged->value, actor: $context->actor->ref(), correlationId: $context->correlationId));

            return count($ids);
        });
    }
}
