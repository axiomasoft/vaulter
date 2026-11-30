<?php

declare(strict_types=1);

namespace Vaulter\Drive\Actions\Files;

use Packman\Attributes\Internal;
use Vaulter\Database\VaulterDatabase;
use Vaulter\Drive\Content\RevisionBlobLinks;
use Vaulter\Drive\Contracts\Deletion\DriveContext as DeletionDriveContext;
use Vaulter\Drive\Contracts\Deletion\NodeDeletionGuard as LegacyDeletionGuard;
use Vaulter\Drive\Contracts\Security\NodeDeletionGuard;
use Vaulter\Drive\Data\Security\NodeDeletionCheck;
use Vaulter\Drive\Data\Snapshots\Mapping\NodeSnapshotMapper;
use Vaulter\Drive\Events\Files\FileRevisionDeleted;
use Vaulter\Drive\Exceptions\CannotDeleteHeadRevisionException;
use Vaulter\Drive\Exceptions\Nodes\NodeNotFoundException;
use Vaulter\Drive\Exceptions\RevisionPinnedException;
use Vaulter\Drive\Models\FileRevision;
use Vaulter\Drive\Models\Node;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Drive\Repositories\DriveStoreRepository;
use Vaulter\Drive\Repositories\FileRevisionStoreRepository;
use Vaulter\Drive\Repositories\FileStoreRepository;
use Vaulter\Drive\Repositories\NodeReadRepository;
use Vaulter\Drive\Support\DriveLifecycle;
use Vaulter\Drive\Support\TreeGuard;
use Vaulter\Events\EventRecorder;
use Vaulter\Support\Identity;

/**
 * Delete one non-current revision of a file — the single path of the API
 * and of the retention pruning. Lock order T(shared) → N(file node) → F(v_files) →
 * R(revision) → Q(drive quota) → C(CAS edges). Under the file and revision locks the
 * head and pinned revisions are refused, so a concurrent new revision or pin
 * cannot slip between the choice and the delete. The revision's bytes leave the
 * quota in one conditional UPDATE; its blobs lose their edges and pins and
 * become GC candidates on the existing path. The node's sequence does not move: the file's
 * content is unchanged.
 *
 * Operations authorize before this command.
 */
#[Internal]
final readonly class DeleteFileRevisionAction
{
    public const string RETENTION_REASON = 'revision-retention';

    public function __construct(
        private VaulterDatabase $database,
        private TreeGuard $tree,
        private NodeReadRepository $nodes,
        private FileStoreRepository $files,
        private FileRevisionStoreRepository $revisions,
        private DriveStoreRepository $drives,
        private RevisionBlobLinks $links,
        private DriveLifecycle $lifecycle,
        private EventRecorder $recorder,
        private NodeSnapshotMapper $nodeSnapshots,
        private LegacyDeletionGuard $legacyGuard,
        private NodeDeletionGuard $deletionGuard,
    ) {}

    public function execute(DriveContext $context, Node $node, FileRevision|int|string $revision): void
    {
        $revisionId = $revision instanceof FileRevision ? $revision->getRawOriginal($revision->getKeyName()) : $revision;

        $this->database->transaction(function () use ($context, $node, $revisionId): void {
            $this->database->lockAggregateShared('drives', $context->driveId());
            $this->lifecycle->assertWritable($context);
            [$lockedNodes, $ancestors] = NodeDeletionCheck::lockNodes($this->tree, $this->nodes, $node, [$node->id]);
            $node = $this->tree->locked($lockedNodes, $node->id);
            if (!$this->tree->sameStorage($node, $context->driveId())) {
                throw NodeNotFoundException::forId($node->id);
            }

            // Retention explicitly includes trash. User deletes and other maintenance
            // callers must still find a live file after acquiring the node lock.
            if (!$context->actor->isSystem() || $context->actor->ref()->reason !== self::RETENTION_REASON) {
                $this->tree->assertLive($node);
            }

            $file = $this->files->lockForUpdate($node->file()->firstOrFail());
            $locked = $file->versions()->whereKey($revisionId)->lockForUpdate()->first()
                ?? throw NodeNotFoundException::forId(Identity::stringify($revisionId));
            if (Identity::stringify($file->current_revision_id) === Identity::stringify($locked->id)) {
                throw CannotDeleteHeadRevisionException::forRevision($locked->id);
            }

            if ($locked->keep_forever) {
                throw RevisionPinnedException::forRevision($locked->id);
            }

            $this->deletionGuard->assertDeletable(new NodeDeletionCheck(
                operation: 'delete_file_revision',
                tenantId: $node->tenant_id === null ? null : (string) $node->tenant_id,
                driveId: (string) $context->driveId(),
                nodeId: (string) $node->id,
                ancestorNodeIds: $ancestors,
                fileId: (string) $file->id,
                revisionId: (string) $locked->id,
                actorRef: NodeDeletionCheck::actorReference($context->actor->ref()),
                affectedNodeIds: [(string) $node->id],
                affectedFileIds: [(string) $file->id],
                affectedRevisionIds: [(string) $locked->id],
            ));
            $this->legacyGuard->assertCanDelete(new DeletionDriveContext(
                tenantId: $context->drive->tenant_id,
                driveId: $context->driveId(),
                nodeIds: [$node->id],
                operation: 'revision.delete',
            ));

            if ($locked->size_bytes > 0) {
                $this->drives->adjustUsedBytes(storage: $context->drive, delta: -$locked->size_bytes);
            }

            // The edges and their pins go before the row: the cascade would leave the pins behind.
            $this->links->detachAll([$locked->id]);

            $this->revisions->delete($locked);

            $this->recorder->record(new FileRevisionDeleted(nodeSnapshots: $this->nodeSnapshots,
                node: $node,
                file: $file,
                revisionId: $locked->id,
                revisionNo: $locked->number,
                sizeBytes: $locked->size_bytes,
                actor: $context->actor->ref(),
                correlationId: $context->correlationId,
            ));
        });
    }
}
